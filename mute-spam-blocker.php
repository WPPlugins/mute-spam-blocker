<?php
/**
 * Plugin Name: MUTE – Contact Form Spam Blocker Without CAPTCHA
 * Plugin URI:  https://mute-it.com/en/
 * Description: Automatically blocks spam from contact forms. No CAPTCHA. No friction. Just one script.
 * Version:           1.3
 * Author:      Ryu-Raku Inc.
 * Author URI:  https://www.ryu-raku.co.jp/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mute-spam-blocker
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'MUTE_VERSION',    '1.3' );
define( 'MUTE_API_BASE',   'https://api.mute-it.com' );
define( 'MUTE_SCRIPT_URL', MUTE_API_BASE . '/client.js' );
define( 'MUTE_STATUS_URL', MUTE_API_BASE . '/wp/status' );
// 契約ステータスのキャッシュ（毎POSTでAPIを叩かないため）
define( 'MUTE_STATUS_TRANSIENT', 'mute_blocking_enabled' );
define( 'MUTE_STATUS_CACHE_TTL', 3600 );  // 正常取得時: 1時間
define( 'MUTE_STATUS_ERROR_TTL', 300 );   // API障害時: 5分（早期リトライ）
function mute_base_url() {
    return ( strpos( get_locale(), 'ja' ) !== false )
        ? 'https://mute-it.com/'
        : 'https://mute-it.com/en/';
}
define( 'MUTE_DASHBOARD',  mute_base_url() . 'dashboard/' );
define( 'MUTE_SIGNUP_URL', mute_base_url() . 'signup/?from=wp' );
define( 'MUTE_APPLY_URL',  mute_base_url() . 'apply/?from=wp' );


// サイトの運営者（ログイン中で、投稿を編集できる人）か。運営者の操作は判定の対象にしない。
// 誰でも会員登録できるサイトがあるため、ログインしているだけでは対象から外さない。
function mute_is_site_staff() {
    return is_user_logged_in() && current_user_can( 'edit_posts' );
}

add_action( 'wp_enqueue_scripts', 'mute_enqueue_script' );
function mute_enqueue_script() {
    if ( mute_is_site_staff() ) return;
    wp_enqueue_script(
        'mute-client',
        MUTE_SCRIPT_URL,
        array(),
        MUTE_VERSION,
        array(
            'strategy'  => 'defer',
            'in_footer' => true,
        )
    );
}

function mute_get_status( $timeout = 10 ) {
    // バージョンを添える。MUTE側の管理画面で、古いまま止まっているサイトを見つけるため。
    $url = add_query_arg( 'v', MUTE_VERSION, MUTE_STATUS_URL );
    // このサイトの鍵で署名する。
    $ts = (string) time();
    $response = wp_remote_get( $url, array(
        'timeout' => $timeout,
        'headers' => array(
            'Origin'     => get_site_url(),
            'X-MUTE-Ts'  => $ts,
            'X-MUTE-Sig' => hash_hmac( 'sha256', $ts . '.status|' . strtolower( mute_home_domain() ), mute_site_key() ),
        ),
    ) );
    if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
        return array( 'status' => 'error' );
    }
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( empty( $body ) || ! isset( $body['status'] ) ) { return array( 'status' => 'error' ); }
    return $body;
}

// ── 契約ステータスによる遮断ゲート ──────────────────────────────────────────
//   スパム遮断（exit）は /wp/status が 'active' を返すときだけ行う。
//   サーバー側は「無料プラン（月間上限内）」「有料プラン」「特別会員」を 'active'、
//   「無料枠の超過」「退会・未登録」を 'stopped' 等として返す（互換のための丸め）。
//   ※スパムIPの通報（/report-spam-ip）はステータスに関わらず継続する。収集は止めない。
function mute_is_blocking_enabled() {
    $cached = get_transient( MUTE_STATUS_TRANSIENT );
    if ( false !== $cached ) {
        return '1' === $cached;
    }

    // フロント側のPOST処理から呼ばれるため、管理画面より短いタイムアウトを使う（結果は1時間保持）。
    $data   = mute_get_status( 3 );
    $status = isset( $data['status'] ) ? $data['status'] : 'error';

    // API障害時は fail-open（遮断しない）。サイトを壊さないため。
    // ただし障害が長引いたときに有料ユーザーが無防備になる時間を短くするため、
    // 'error' のキャッシュだけは短命にしてリトライを早める。
    if ( 'error' === $status ) {
        set_transient( MUTE_STATUS_TRANSIENT, '0', MUTE_STATUS_ERROR_TTL );
        return false;
    }

    $enabled = ( 'trial' === $status || 'active' === $status );
    // 今月の無料枠を使い切っている間は '2'（止めずに、止めるはずだった送信を数える）。
    $observe = ! $enabled && ! empty( $data['over_quota'] );
    set_transient( MUTE_STATUS_TRANSIENT, $enabled ? '1' : ( $observe ? '2' : '0' ), MUTE_STATUS_CACHE_TTL );
    return $enabled;
}

// 今月の無料枠を使い切っていて、止めずに数えるだけの状態か。
function mute_is_observing() {
    if ( mute_is_blocking_enabled() ) return false;
    return '2' === get_transient( MUTE_STATUS_TRANSIENT );
}

// ── ステータス文字列のキャッシュ（表示用）──────────────────────────────────
// mute_is_blocking_enabled() の transient は真偽値しか持たず「未登録かどうか」を
// 判別できないため、表示用に status 文字列を別途キャッシュする。
define( 'MUTE_STATUS_STR_TRANSIENT', 'mute_status_str' );
function mute_get_status_string() {
    $cached = get_transient( MUTE_STATUS_STR_TRANSIENT );
    if ( false !== $cached ) { return $cached; }
    $data   = mute_get_status( 5 );
    $status = isset( $data['status'] ) ? $data['status'] : 'error';
    // ★'unregistered' を1時間キャッシュすると、ドメイン登録を済ませたあとも
    //   「認証が未完了です」の警告が最大1時間出続ける（2026-09-29 報告）。
    //   未登録・エラーのときは短く持ち、登録後すみやかに表示が切り替わるようにする。
    $ttl = ( 'error' === $status || 'unregistered' === $status )
        ? MUTE_STATUS_ERROR_TTL
        : MUTE_STATUS_CACHE_TTL;
    set_transient( MUTE_STATUS_STR_TRANSIENT, $status, $ttl );
    return $status;
}

// ── プラグイン一覧：未登録のときだけ、行の直下に警告を出す ────────────────────
// 有効化直後にWordPressが必ずこの画面へ戻すため、認証を促す最初の接点になる。
// ※全管理画面に出す admin_notices は使わない。WordPress.org のガイドラインと
//   ユーザー体験の観点から、通知はこの画面に限定する。
add_action( 'after_plugin_row_' . plugin_basename( __FILE__ ), 'mute_plugin_row_notice', 10, 3 );
function mute_plugin_row_notice( $plugin_file, $plugin_data, $status ) {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    if ( 'unregistered' !== mute_get_status_string() ) { return; }
    // ★MUTEのサイトへ飛ばさない。設定はこの管理画面の中で完結する。
    $signup = admin_url( 'admin.php?page=mute-spam-blocker' );
    ?>
    <tr class="plugin-update-tr active">
      <td colspan="4" class="plugin-update colspanchange">
        <div class="update-message notice inline notice-error notice-alt">
          <p>
            <strong><?php esc_html_e( 'Domain authentication is not complete — spam is not being blocked.', 'mute-spam-blocker' ); ?></strong><br>
            <?php esc_html_e( 'The plugin is active, but MUTE works on a per-domain basis. Until this domain is authenticated, sales emails and spam keep coming through exactly as before.', 'mute-spam-blocker' ); ?>
            <a href="<?php echo esc_url( $signup ); ?>"><strong><?php esc_html_e( 'Open MUTE and start blocking', 'mute-spam-blocker' ); ?></strong></a>
          </p>
        </div>
      </td>
    </tr>
    <?php
}

add_action( 'admin_menu', 'mute_add_admin_menu' );
function mute_add_admin_menu() {
    add_menu_page( 'MUTE Spam Blocker', 'MUTE', 'manage_options', 'mute-spam-blocker', 'mute_admin_page',
        'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none"><path fill="#a7f3d0" d="M10 1.5L3 4.5v5c0 4.1 3 7.9 7 8.9 4-1 7-4.8 7-8.9v-5L10 1.5z"/><path fill="#0d9488" d="M7 9.5l2 2 4-4" stroke="#0d9488" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>' ), 80 );
}

add_action( 'admin_enqueue_scripts', 'mute_admin_enqueue' );
function mute_admin_enqueue( $hook ) {
    if ( $hook !== 'toplevel_page_mute-spam-blocker' ) { return; }
    // ★CSSの更新時刻をバージョンに使う。
    //   MUTE_VERSION だけだと、同じバージョンのままCSSを直したときに
    //   ブラウザが古いCSSを掴んだままになり、見た目が変わらない。
    $mute_css_path = plugin_dir_path( __FILE__ ) . 'assets/css/admin.css';
    $mute_css_ver  = file_exists( $mute_css_path ) ? (string) filemtime( $mute_css_path ) : MUTE_VERSION;
    wp_enqueue_style( 'mute-admin-css', plugin_dir_url( __FILE__ ) . 'assets/css/admin.css', array(), $mute_css_ver );
    wp_register_script( 'mute-admin', false, array(), MUTE_VERSION, true );
    wp_enqueue_script( 'mute-admin' );
    wp_add_inline_script( 'mute-admin',
        '(function(){' .
        'window.addEventListener("focus",function(){' .
        'setTimeout(function(){location.reload();},1500);' .
        '},{once:true});' .
        '})();'
    );
}

function mute_admin_page() {
    // 有料申込・解約の直後に管理画面を開いたとき、最大1時間待たずに
    // 遮断の有効/無効が切り替わるようキャッシュを捨ててから取得する。
    delete_transient( MUTE_STATUS_TRANSIENT );
    // 表示用キャッシュも一緒に捨てる。これが無いと、登録前に一度この画面を開いた場合に
    // 「認証が未完了」の警告が最大1時間残り続ける。
    delete_transient( MUTE_STATUS_STR_TRANSIENT );
    $data      = mute_get_status();
    $status    = isset( $data['status'] )         ? $data['status']               : 'error';
    $domain    = isset( $data['domain'] )         ? $data['domain']               : get_site_url();
    $days_left = isset( $data['days_left'] )      ? (int) $data['days_left']      : null;
    $blocked   = isset( $data['blocked_30days'] ) ? (int) $data['blocked_30days'] : 0;
    $wp_token  = isset( $data['token'] )          ? $data['token']                : '';
    // 無料プラン（月100件）対応で追加されたフィールド。
    // 旧サーバー応答との互換のため、未定義でも動くようにフォールバックを持つ。
    $plan      = isset( $data['plan'] )           ? $data['plan']                 : '';   // free | paid | special
    $limit     = isset( $data['free_limit'] )     ? (int) $data['free_limit']     : 0;
    $used      = isset( $data['block_count'] )    ? (int) $data['block_count']    : 0;
    $over      = ! empty( $data['over_quota'] );
    $missed    = isset( $data['missed_month'] )   ? (int) $data['missed_month']   : 0;
    $apply_url = $wp_token
        ? mute_base_url() . 'apply/?token=' . rawurlencode( $wp_token ) . '&from=wp'
        : MUTE_APPLY_URL;

    // 登録フォームの初期値。WordPressがすでに持っている値をそのまま使い、入力の手間をなくす。
    $reg_domain  = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    $reg_email   = (string) get_option( 'admin_email' );
    $reg_company = (string) get_bloginfo( 'name' );

    // 登録直後のリダイレクトで付く結果表示。
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice; no action is taken.
    $reg_result  = isset( $_GET['mute_result'] ) ? sanitize_key( wp_unslash( $_GET['mute_result'] ) ) : '';
    ?>
    <?php if ( $reg_result ) :
        list( $reg_type, $reg_text ) = mute_register_message( $reg_result ); ?>
        <div class="notice notice-<?php echo esc_attr( $reg_type ); ?> is-dismissible" style="margin:16px 20px 0 0;">
            <p><?php echo esc_html( $reg_text ); ?></p>
        </div>
    <?php endif; ?>
    <div class="mute-wrap">
        <div class="mute-header">
            <span class="mute-logo">MUTE</span>
            <span class="mute-tagline">Spam Blocker</span>
        </div>

        <?php if ( $status === 'unregistered' ) : ?>
        <div class="mute-card mute-card--warn" id="mute-unregistered-block">
            <p class="mute-notice-title"><?php esc_html_e( '⛔ Spam is not being blocked yet', 'mute-spam-blocker' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'mute_register' ); ?>
                <input type="hidden" name="action" value="mute_register">
                <div class="mute-row">
                    <span class="mute-label"><?php esc_html_e( 'Domain', 'mute-spam-blocker' ); ?></span>
                    <span class="mute-value"><?php echo esc_html( $reg_domain ); ?></span>
                </div>
                <div class="mute-row">
                    <label class="mute-label" for="mute-email"><?php esc_html_e( 'Email', 'mute-spam-blocker' ); ?></label>
                    <input type="email" id="mute-email" name="mute_email" class="regular-text" required
                           value="<?php echo esc_attr( $reg_email ); ?>" style="max-width:280px;">
                </div>
                <div class="mute-row">
                    <label class="mute-label" for="mute-company"><?php esc_html_e( 'Company or site name', 'mute-spam-blocker' ); ?></label>
                    <input type="text" id="mute-company" name="mute_company" class="regular-text" required
                           value="<?php echo esc_attr( $reg_company ); ?>" style="max-width:280px;">
                </div>
                <p class="mute-start-wrap">
                    <button type="submit" id="mute-register-btn" class="mute-btn mute-btn--primary mute-btn--hero"
                            data-busy="<?php echo esc_attr__( 'Verifying…', 'mute-spam-blocker' ); ?>"><?php esc_html_e( 'Start for free', 'mute-spam-blocker' ); ?></button>
                </p>
                <script>
                // 登録には数秒かかる。押しても何も起きないように見えると
                // 二重に押されるうえ、止まったと思われるのでボタンで状態を示す。
                document.currentScript.closest('form').addEventListener('submit', function () {
                    var b = document.getElementById('mute-register-btn');
                    if (!b) { return; }
                    b.textContent = b.dataset.busy;
                    b.style.opacity = '0.7';
                    b.style.pointerEvents = 'none';
                });
                </script>
                <p class="mute-start-note"><?php esc_html_e( '100 blocks a month, free forever.', 'mute-spam-blocker' ); ?></p>
            </form>
            <div class="mute-multisite-note" style="margin-top:40px;">
                <strong><?php esc_html_e( 'WordPress Multisite users:', 'mute-spam-blocker' ); ?></strong>
                <?php esc_html_e( 'If your sites use different domains, each domain requires a separate MUTE account.', 'mute-spam-blocker' ); ?>
            </div>
        </div>

        <?php elseif ( $status !== 'cancelled' && $plan === 'free' && $over ) : ?>
        <div class="mute-card mute-card--expired">
            <p class="mute-notice-title"><?php esc_html_e( '⚠️ Monthly free limit reached — blocking has stopped', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text">
                <?php
                /* translators: %d: monthly free block limit */
                printf( esc_html__( 'You have used all %d free blocks this month. Spam is reaching your inbox right now. The count resets on the 1st of next month.', 'mute-spam-blocker' ), (int) $limit );
                ?>
            </p>
            <?php if ( $missed > 0 ) : ?>
            <p class="mute-notice-text"><strong>
                <?php
                /* translators: 1: spam caught this month, 2: spam blocked, 3: spam that got through after the free limit */
                printf( esc_html__( 'Spam MUTE caught this month: %1$d (%2$d blocked / %3$d got through after the free limit).', 'mute-spam-blocker' ), (int) ( $used + $missed ), (int) $used, (int) $missed );
                ?>
            </strong></p>
            <?php endif; ?>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade for unlimited blocking', 'mute-spam-blocker' ); ?></a>
        </div>
        <div class="mute-card">
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( 'Authenticated Domain', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value"><?php echo esc_html( $domain ); ?></span>
            </div>
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( 'Blocked this month', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value mute-status--stopped"><?php echo esc_html( number_format( $used ) . ' / ' . number_format( $limit ) ); ?></span>
            </div>
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( '📊 Blocked (last 30 days)', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value mute-blocked"><?php echo esc_html( number_format( $blocked ) ); ?></span>
            </div>
        </div>
        <div class="mute-card mute-card--actions">
            <a href="<?php echo esc_url( MUTE_DASHBOARD ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--secondary"><?php esc_html_e( 'Open Dashboard', 'mute-spam-blocker' ); ?></a>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade for unlimited blocking', 'mute-spam-blocker' ); ?></a>
        </div>

        <?php elseif ( $status !== 'cancelled' && $plan === 'free' ) : ?>
        <div class="mute-grid">
            <div class="mute-card">
                <div class="mute-row">
                    <span class="mute-label"><?php esc_html_e( 'Authenticated Domain', 'mute-spam-blocker' ); ?></span>
                    <span class="mute-value"><?php echo esc_html( $domain ); ?></span>
                </div>
                <div class="mute-row">
                    <span class="mute-label"><?php esc_html_e( 'Status', 'mute-spam-blocker' ); ?></span>
                    <span class="mute-value mute-status--active"><?php esc_html_e( '✅ Spam blocking is active', 'mute-spam-blocker' ); ?></span>
                </div>
                <div class="mute-row">
                    <span class="mute-label"><?php esc_html_e( '📊 Blocked (last 30 days)', 'mute-spam-blocker' ); ?></span>
                    <span class="mute-value mute-blocked"><?php echo esc_html( number_format( $blocked ) ); ?></span>
                </div>
            </div>
            <div class="mute-card mute-card--trial">
                <p class="mute-trial-label"><?php esc_html_e( 'Free plan — blocks used this month', 'mute-spam-blocker' ); ?></p>
                <p class="mute-trial-days"><?php echo esc_html( number_format( $used ) ); ?></p>
                <p class="mute-trial-unit"><?php echo esc_html( '/ ' . number_format( $limit ) ); ?></p>
                <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade for unlimited blocking', 'mute-spam-blocker' ); ?></a>
            </div>
        </div>
        <div class="mute-card mute-card--actions">
            <a href="<?php echo esc_url( MUTE_DASHBOARD ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--secondary"><?php esc_html_e( 'Open Dashboard', 'mute-spam-blocker' ); ?></a>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade for unlimited blocking', 'mute-spam-blocker' ); ?></a>
        </div>

        <?php elseif ( $status === 'cancelled' ) : ?>
        <div class="mute-card mute-card--expired">
            <p class="mute-notice-title"><?php esc_html_e( '⚠️ This account has been closed', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'This MUTE account has been closed and spam blocking is stopped. To use MUTE again, please register this domain once more.', 'mute-spam-blocker' ); ?></p>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Start using MUTE again', 'mute-spam-blocker' ); ?></a>
        </div>
        <div class="mute-card">
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( 'Authenticated Domain', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value"><?php echo esc_html( $domain ); ?></span>
            </div>
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( 'Status', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value mute-status--stopped"><?php esc_html_e( '⛔ Spam blocking is stopped', 'mute-spam-blocker' ); ?></span>
            </div>
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( '📊 Blocked (last 30 days)', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value mute-blocked"><?php echo esc_html( number_format( $blocked ) ); ?></span>
            </div>
            <?php
            $dashboard_link = '<a href="' . esc_url( MUTE_DASHBOARD ) . '" target="_blank" rel="noopener">' . esc_html__( 'Dashboard', 'mute-spam-blocker' ) . '</a>';
            /* translators: %s: link to MUTE Dashboard */
            printf( '<p class="mute-dashboard-note">' . esc_html__( '※ View graphs on your %s.', 'mute-spam-blocker' ) . '</p>', wp_kses( $dashboard_link, array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ) );
            ?>
        </div>
        <div class="mute-card mute-card--actions">
            <a href="<?php echo esc_url( MUTE_DASHBOARD ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--secondary"><?php esc_html_e( 'Open Dashboard', 'mute-spam-blocker' ); ?></a>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Start using MUTE again', 'mute-spam-blocker' ); ?></a>
        </div>

        <?php elseif ( $status === 'active' ) : ?>
        <div class="mute-grid">
            <div class="mute-card">
                <div class="mute-row">
                    <span class="mute-label"><?php esc_html_e( 'Authenticated Domain', 'mute-spam-blocker' ); ?></span>
                    <span class="mute-value"><?php echo esc_html( $domain ); ?></span>
                </div>
                <div class="mute-row">
                    <span class="mute-label"><?php esc_html_e( 'Status', 'mute-spam-blocker' ); ?></span>
                    <span class="mute-value mute-status--active"><?php esc_html_e( '✅ Spam blocking is active', 'mute-spam-blocker' ); ?></span>
                </div>
            </div>
            <div class="mute-card" style="text-align:center;display:flex;flex-direction:column;align-items:center;justify-content:center;">
                <p class="mute-trial-label"><?php esc_html_e( '📊 Blocked (last 30 days)', 'mute-spam-blocker' ); ?></p>
                <p class="mute-blocked-inline">
                    <span class="mute-trial-days" style="font-size:3.5rem;"><?php echo esc_html( number_format( $blocked ) ); ?></span>
                </p>
                <?php
                $dashboard_link = '<a href="' . esc_url( MUTE_DASHBOARD ) . '" target="_blank" rel="noopener">' . esc_html__( 'Dashboard', 'mute-spam-blocker' ) . '</a>';
                /* translators: %s: link to MUTE Dashboard */
                printf( '<p class="mute-dashboard-note" style="border-top:none;margin:0;padding:0;">' . esc_html__( '※ View graphs on your %s.', 'mute-spam-blocker' ) . '</p>', wp_kses( $dashboard_link, array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ) );
                ?>
            </div>
        </div>
        <div class="mute-card mute-card--actions">
            <div>
                <a href="<?php echo esc_url( MUTE_DASHBOARD ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--secondary"><?php esc_html_e( 'Open Dashboard', 'mute-spam-blocker' ); ?></a>
                <?php
                $dashboard_link2 = '<a href="' . esc_url( MUTE_DASHBOARD ) . '" target="_blank" rel="noopener">' . esc_html__( 'MUTE Dashboard', 'mute-spam-blocker' ) . '</a>';
                /* translators: %s: link to MUTE Dashboard */
                printf( '<p class="mute-cancel-note">' . esc_html__( '※ To cancel or change your plan, visit your %s.', 'mute-spam-blocker' ) . '</p>', wp_kses( $dashboard_link2, array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ) );
                ?>
            </div>
        </div>

        <?php else : ?>
        <div class="mute-card mute-card--warn">
            <p class="mute-notice-title"><?php esc_html_e( 'Status Unavailable', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'Could not connect to mute-it.com. Please try again later.', 'mute-spam-blocker' ); ?></p>
            <a href="<?php echo esc_url( MUTE_DASHBOARD ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--secondary"><?php esc_html_e( 'Open Dashboard', 'mute-spam-blocker' ); ?></a>
        </div>
        <?php endif; ?>

        <div class="mute-manual-note">
            <strong><?php esc_html_e( 'Previously added the MUTE script manually?', 'mute-spam-blocker' ); ?></strong>
            <?php esc_html_e( 'Please remove the manually placed <script> tag from your site to avoid duplicate insertion.', 'mute-spam-blocker' ); ?>
        </div>
    </div>
    <?php
}

// 無効化したら、予約した処理（鍵の登録・スパムIPの報告）を残さない
register_deactivation_hook( __FILE__, 'mute_clear_scheduled' );
function mute_clear_scheduled() {
    wp_unschedule_hook( 'mute_bind_key_event' );
    wp_unschedule_hook( 'mute_report_spam_ip_event' );
}

register_uninstall_hook( __FILE__, 'mute_uninstall' );
function mute_uninstall() {
    mute_clear_scheduled();
    delete_transient( MUTE_STATUS_TRANSIENT );
    delete_transient( MUTE_STATUS_STR_TRANSIENT );
    // 利用開始まわりで使う一時データも残さない。
    delete_transient( 'mute_register_challenge' );
    delete_option( 'mute_activation_redirect' );
    delete_option( 'mute_site_key' );
    delete_option( 'mute_site_key_bound' );
    delete_transient( 'mute_bind_key_tried' );
}

// ── MUTEが差し込んだ非表示の項目を $_POST から取り除く ──────────────────────────
//   通知メールや自動返信メールに載らないよう、フォームプラグインが POST を処理する前
//   （優先度11）に取り除く。
add_action( 'init', 'mute_strip_own_fields', 11 );
function mute_strip_own_fields() {
    if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
        return;
    }
    // 確認画面など、この送信を受けて表示し直すフォームには、最初のページの確認用の項目を引き継ぐ
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only detects whether this is a REST request.
    $is_rest = isset( $_GET['rest_route'] ) || false !== strpos( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', '/' . trim( rest_get_url_prefix(), '/' ) . '/' );
    mute_carry_ticket( ! wp_doing_ajax() && ! $is_rest );
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Removing our own fields only; no data is read or acted upon.
    foreach ( array_keys( $_POST ) as $key ) {
        if ( 'mute_token' === $key
             || 'mute_ft' === $key
             || preg_match( '/^hp_[0-9a-f]{10}$/', $key )
             || preg_match( '/^tk_\d{8}$/', $key ) ) {
            unset( $_POST[ $key ] );
            unset( $_REQUEST[ $key ] );
        }
    }
    if ( isset( $_POST['action'], $_POST['formData'] ) && 'nf_ajax_submit' === $_POST['action'] && is_string( $_POST['formData'] ) ) {
        $data = json_decode( wp_unslash( $_POST['formData'] ), true );
        if ( is_array( $data ) && isset( $data['extra'] ) && is_array( $data['extra'] )
             && ( isset( $data['extra']['mute_ft'] ) || isset( $data['extra']['mute_token'] ) ) ) {
            unset( $data['extra']['mute_ft'], $data['extra']['mute_token'] );
            $form_data            = wp_slash( wp_json_encode( $data ) );
            $_POST['formData']    = $form_data;
            $_REQUEST['formData'] = $form_data;
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
}

// ── 有効化したらMUTEの画面へ連れていく ────────────────────────────────────────
//   有効化後はプラグイン一覧に戻るため、「登録しないと何も起きない」ことに
//   気づかないまま離脱していた。サイドメニューに項目が増えても気づかれない。
register_activation_hook( __FILE__, 'mute_on_activate' );
function mute_on_activate() {
    update_option( 'mute_activation_redirect', 1 );
}

add_action( 'admin_init', 'mute_activation_redirect' );
function mute_activation_redirect() {
    if ( ! get_option( 'mute_activation_redirect' ) ) { return; }
    delete_option( 'mute_activation_redirect' );
    // 複数プラグインの一括有効化のときは邪魔になるので何もしない。
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading WordPress's own activation flag only.
    if ( isset( $_GET['activate-multi'] ) ) { return; }
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    wp_safe_redirect( admin_url( 'admin.php?page=mute-spam-blocker' ) );
    exit;
}

// ── 翻訳の読み込み ──────────────────────────────────────────────────────────
//   WP4.6以降の自動ロードが読むのは wp-content/languages/plugins/ に配信される
//   言語パックだけで、プラグインに同梱した languages/ は読まれない。
//   そのため新しい文言が英語のまま出ていた。同梱ぶんを明示的に読み込む。
add_action( 'init', 'mute_load_textdomain', 1 );
function mute_load_textdomain() {
    // ★同梱の翻訳を「先に」読むこと。
    //   load_plugin_textdomain() は wp-content/languages/plugins/ に配信済みの
    //   言語パックが見つかると、その時点で打ち切って同梱ぶんを読まない。
    //   配信ぶんは前のバージョン時点の内容なので、新しい文言が英語のまま出てしまう。
    //   先に読み込んでおけば、あとから読まれる配信ぶんに上書きされない。
    $locale = determine_locale();
    $mofile = plugin_dir_path( __FILE__ ) . 'languages/mute-spam-blocker-' . $locale . '.mo';
    if ( is_readable( $mofile ) ) {
        load_textdomain( 'mute-spam-blocker', $mofile, $locale );
    }
    // 配信ぶんも読む（同梱に無い文言はこちらで補われる）
    $packfile = WP_LANG_DIR . '/plugins/mute-spam-blocker-' . $locale . '.mo';
    if ( is_readable( $packfile ) ) {
        load_textdomain( 'mute-spam-blocker', $packfile, $locale );
    }
}

// ── サイト内で登録を完結させる仕組み ──────────────────────────────────────────
//   これまでは MUTE のサイトへ移動して4項目を入力してもらっていた。
//   インストールしても登録まで進まない人が大半だったため、
//   管理画面から出ずにボタン1つで登録できるようにしている。
//   ★「有効化しただけで自動送信」は WordPress.org のガイドライン違反になる。
//     値は埋めておくが、送信は必ず本人のボタン操作を経ること。

// MUTE から「本当にこのドメインで動いているか」を確認しに来たときの応答。
// 直前に自分が作った合言葉を持っているのは、このサイトのプラグインだけ。
add_action( 'init', 'mute_answer_challenge', 1 );
function mute_answer_challenge() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public verification endpoint; only a fixed response is returned.
    if ( ! isset( $_GET['mute_challenge'] ) ) { return; }
    // 鍵の登録の確認（/wp/bind-key）。鍵そのものではなくハッシュだけを返す。
    if ( isset( $_GET['mute_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same as above.
        nocache_headers();
        header( 'Content-Type: text/plain; charset=utf-8' );
        header( 'X-Robots-Tag: noindex' );
        echo 'MUTE-KEY:' . esc_html( hash( 'sha256', mute_site_key() ) );
        exit;
    }
    $code = get_transient( 'mute_register_challenge' );
    // キャッシュプラグインやCDNに載ると、古い合言葉が返って確認に失敗する。
    nocache_headers();
    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'X-Robots-Tag: noindex' );
    if ( $code ) {
        echo 'MUTE-OKH:' . esc_html( hash( 'sha256', $code ) );
    }
    exit;
}

// 登録ボタンの送信先。
add_action( 'admin_post_mute_register', 'mute_handle_register' );
function mute_handle_register() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to do this.', 'mute-spam-blocker' ) );
    }
    check_admin_referer( 'mute_register' );

    $email   = isset( $_POST['mute_email'] )   ? sanitize_email( wp_unslash( $_POST['mute_email'] ) )        : '';
    $company = isset( $_POST['mute_company'] ) ? sanitize_text_field( wp_unslash( $_POST['mute_company'] ) ) : '';
    $domain  = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

    if ( ! is_email( $email ) )       { mute_register_redirect( 'invalid_email' ); }
    if ( '' === trim( $company ) )    { mute_register_redirect( 'missing_company' ); }
    if ( '' === $domain )             { mute_register_redirect( 'invalid_domain' ); }

    // 合言葉を作って一時保存する。MUTE はこのあと当サイトへ確認しに来る。
    try {
        $code = bin2hex( random_bytes( 16 ) );
    } catch ( Exception $e ) {
        mute_register_redirect( 'failed' );
    }
    set_transient( 'mute_register_challenge', $code, 5 * MINUTE_IN_SECONDS );

    // MUTE 側が当サイトへ確認に来るぶん、待ち時間は長めに取る。
    $response = wp_remote_post( MUTE_API_BASE . '/wp/register', array(
        'timeout' => 25,
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'domain'         => $domain,
            'email'          => $email,
            'company'        => $company,
            'challenge'      => $code,
            'plugin_version' => MUTE_VERSION,
            'lang'           => ( strpos( get_locale(), 'ja' ) !== false ) ? 'ja' : 'en',
        ) ),
    ) );

    // 合言葉は使い捨て。成否にかかわらず消す。
    delete_transient( 'mute_register_challenge' );

    if ( is_wp_error( $response ) ) { mute_register_redirect( 'network' ); }

    $code_http = wp_remote_retrieve_response_code( $response );
    $body      = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( 200 === $code_http && ! empty( $body['success'] ) ) {
        // 表示用キャッシュを捨てて、次の画面表示で「登録済み」に切り替わるようにする。
        delete_transient( MUTE_STATUS_TRANSIENT );
        delete_transient( MUTE_STATUS_STR_TRANSIENT );
        mute_register_redirect( 'ok' );
    }

    $reason = isset( $body['error'] ) ? sanitize_key( $body['error'] ) : 'failed';
    mute_register_redirect( $reason );
}

function mute_register_redirect( $result ) {
    wp_safe_redirect( add_query_arg(
        'mute_result',
        rawurlencode( $result ),
        admin_url( 'admin.php?page=mute-spam-blocker' )
    ) );
    exit;
}

// 登録結果の通知文。
function mute_register_message( $result ) {
    switch ( $result ) {
        case 'ok':
            return array( 'success', __( 'You are all set. Spam blocking has started on this site.', 'mute-spam-blocker' ) );
        case 'verification_failed':
            return array( 'error', __( 'We could not reach this site from the outside, so we could not confirm it is yours. If the site is password-protected, under maintenance, or not yet public, please try again once it is reachable.', 'mute-spam-blocker' ) );
        case 'email_in_use':
            return array( 'error', __( 'That email address is already used for another site. Please use a different one.', 'mute-spam-blocker' ) );
        case 'already_registered':
            return array( 'error', __( 'This domain is already in use.', 'mute-spam-blocker' ) );
        case 'invalid_email':
            return array( 'error', __( 'Please enter a valid email address.', 'mute-spam-blocker' ) );
        case 'missing_company':
            return array( 'error', __( 'Please enter a company or site name.', 'mute-spam-blocker' ) );
        case 'network':
            return array( 'error', __( 'Could not reach MUTE. Please check your connection and try again.', 'mute-spam-blocker' ) );
        case 'too many requests':
        case 'too_many_requests':
            return array( 'error', __( 'Too many attempts. Please wait a while and try again.', 'mute-spam-blocker' ) );
        default:
            return array( 'error', __( 'Could not start. Please try again in a moment.', 'mute-spam-blocker' ) );
    }
}

// ── 直接POSTブロック ────────────────────────────────────────────────────────────

// ── サイトの鍵 ──────────────────────────────────────────────────────────────────
//   MUTE への報告に署名を付けるための、このサイトだけの鍵。MUTE には /wp/bind-key で登録する。
//   登録のとき MUTE はこのサイトへ確認しに来て、鍵のハッシュを返せるかを見る（mute_answer_challenge）。
function mute_site_key() {
    $key = (string) get_option( 'mute_site_key', '' );
    if ( ! preg_match( '/^[a-f0-9]{64}$/', $key ) ) {
        $key = bin2hex( random_bytes( 32 ) );
        update_option( 'mute_site_key', $key, false );
        delete_option( 'mute_site_key_bound' );
    }
    return $key;
}

function mute_home_domain() {
    return preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}

// 鍵を MUTE に登録する。管理画面を開いたときに、まだなら1時間に1回まで試す（WP-Cronで実行）。
add_action( 'admin_init', 'mute_maybe_schedule_bind_key' );
function mute_maybe_schedule_bind_key() {
    if ( get_option( 'mute_site_key_bound' ) === hash( 'sha256', mute_site_key() ) ) return;
    if ( get_transient( 'mute_bind_key_tried' ) ) return;
    set_transient( 'mute_bind_key_tried', 1, HOUR_IN_SECONDS );
    if ( ! wp_next_scheduled( 'mute_bind_key_event' ) ) {
        wp_schedule_single_event( time(), 'mute_bind_key_event' );
    }
}

add_action( 'mute_bind_key_event', 'mute_bind_site_key' );
function mute_bind_site_key() {
    $key      = mute_site_key();
    $response = wp_remote_post( MUTE_API_BASE . '/wp/bind-key', array(
        'timeout' => 15,
        'body'    => wp_json_encode( array( 'domain' => mute_home_domain(), 'key' => $key ) ),
        'headers' => array( 'Content-Type' => 'application/json' ),
    ) );
    if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
        update_option( 'mute_site_key_bound', hash( 'sha256', $key ), false );
    }
}

// /report-spam-ip への送信。本文に署名を付ける。
function mute_report_post( $data, $timeout, $blocking = true ) {
    $body = wp_json_encode( $data );
    $ts   = (string) time();
    wp_remote_post( MUTE_API_BASE . '/report-spam-ip', array(
        'timeout'  => $timeout,
        'blocking' => $blocking,
        'body'     => $body,
        'headers'  => array(
            'Content-Type' => 'application/json',
            'X-MUTE-Ts'    => $ts,
            'X-MUTE-Sig'   => hash_hmac( 'sha256', $ts . '.' . $body, mute_site_key() ),
        ),
    ) );
}

// スパムIPの報告を、WP-Cron の予約に回す（送信への応答を待たせない）。
// 予約が MUTE_REPORT_QUEUE_MAX 件を超えたとき・WP-Cron が無効のときは、予約せずにその場で送る（待たない送り方）。
define( 'MUTE_REPORT_QUEUE_MAX', 20 );
function mute_queue_spam_ip_report( $ip, $reason = '' ) {
    $send_now = ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
    if ( ! $send_now ) {
        if ( wp_next_scheduled( 'mute_report_spam_ip_event', array( $ip ) ) ) return;
        $queued = 0;
        if ( function_exists( '_get_cron_array' ) ) {
            foreach ( (array) _get_cron_array() as $hooks ) {
                if ( isset( $hooks['mute_report_spam_ip_event'] ) ) $queued += count( $hooks['mute_report_spam_ip_event'] );
            }
        }
        $send_now = $queued >= MUTE_REPORT_QUEUE_MAX;
    }
    if ( $send_now ) {
        $data = array( 'ip' => $ip, 'domain' => wp_parse_url( home_url(), PHP_URL_HOST ) );
        if ( '' !== $reason ) $data['reason'] = $reason;
        mute_report_post( $data, 1, false );
        return;
    }
    wp_schedule_single_event( time(), 'mute_report_spam_ip_event', array( $ip ) );
}

// バックグラウンドでスパムIPを報告するWP-Cronイベント
add_action( 'mute_report_spam_ip_event', 'mute_report_spam_ip' );
function mute_report_spam_ip( $ip ) {
    if ( empty( $ip ) ) return;
    $domain = wp_parse_url( home_url(), PHP_URL_HOST );
    mute_report_post( array( 'ip' => $ip, 'domain' => $domain ), 5 );
}

// Cloudflare の公式IPレンジ（https://www.cloudflare.com/ips/ ／2026-08-27 取得・2026-12-06 確認：変更なし）。

function mute_cloudflare_ranges() {
    return array(
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    );
}

// IP が CIDR の一覧のどれかに入っているか（IPv4・IPv6 両対応）。
function mute_ip_in_ranges( $ip, $ranges ) {
    $bin = @inet_pton( $ip );
    if ( false === $bin ) return false;
    foreach ( $ranges as $cidr ) {
        list( $net, $bits ) = explode( '/', $cidr );
        $net_bin = @inet_pton( $net );
        if ( false === $net_bin || strlen( $net_bin ) !== strlen( $bin ) ) continue;
        $bits  = (int) $bits;
        $bytes = intdiv( $bits, 8 );
        if ( substr( $bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) continue;
        $rest = $bits % 8;
        if ( 0 === $rest ) return true;
        $mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
        if ( ( $bin[ $bytes ] & $mask ) === ( $net_bin[ $bytes ] & $mask ) ) return true;
    }
    return false;
}

// 内部・予約アドレスか（同じサーバー内のプロキシなど）。
function mute_is_private_ip( $ip ) {
    return false !== filter_var( $ip, FILTER_VALIDATE_IP )
        && false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

// 送信元のIP。CF-Connecting-IP は Cloudflare から届いたときだけ、X-Forwarded-For は
// 同じサーバー内のプロキシから届いたときだけ使い、それ以外は REMOTE_ADDR を使う。
// 特殊な構成のサイトは mute_client_ip フィルターで差し替えられる。
function mute_client_ip() {
    $server = static function ( $key ) {
        return isset( $_SERVER[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) ) : '';
    };
    $remote = $server( 'REMOTE_ADDR' );
    $ip     = $remote;
    if ( mute_is_private_ip( $remote ) && '' !== $server( 'HTTP_X_FORWARDED_FOR' ) ) {
        foreach ( array_reverse( explode( ',', $server( 'HTTP_X_FORWARDED_FOR' ) ) ) as $hop ) {
            $hop = trim( $hop );
            if ( false === filter_var( $hop, FILTER_VALIDATE_IP ) ) break;
            $ip = $hop;
            if ( ! mute_is_private_ip( $hop ) ) break;
        }
    }
    if ( '' !== $server( 'HTTP_CF_CONNECTING_IP' ) && mute_ip_in_ranges( $ip, mute_cloudflare_ranges() ) ) {
        $cf = $server( 'HTTP_CF_CONNECTING_IP' );
        if ( false !== filter_var( $cf, FILTER_VALIDATE_IP ) ) $ip = $cf;
    }
    if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) $ip = '';
    return (string) apply_filters( 'mute_client_ip', $ip );
}

// 遮断した送信をMUTEに記録する。遮断する直前にのみ呼ぶこと。
function mute_report_block( $ip, $reason, $ft = '' ) {
    if ( empty( $ip ) ) return;
    $domain  = wp_parse_url( home_url(), PHP_URL_HOST );
    $ua      = isset( $_SERVER['HTTP_USER_AGENT'] )   ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : '';
    $country = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) ) : '';
    mute_report_post( array(
        'ip'      => $ip,
        'domain'  => $domain,
        'blocked' => true,
        'reason'  => $reason,
        'ft'      => $ft,
        'bh'      => mute_body_hash(),
        'ua'      => $ua,
        'country' => $country,
    ), 3 );
}

// 止めるはずだった送信をMUTEに記録する（無料枠を使い切っている間）。送信は止めない。
function mute_report_miss( $ip, $reason, $ft = '' ) {
    if ( empty( $ip ) ) return;
    $ua      = isset( $_SERVER['HTTP_USER_AGENT'] )   ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : '';
    $country = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) ) : '';
    mute_report_post( array(
        'ip'      => $ip,
        'domain'  => wp_parse_url( home_url(), PHP_URL_HOST ),
        'missed'  => true,
        'reason'  => $reason,
        'ft'      => $ft,
        'bh'      => mute_body_hash(),
        'ua'      => $ua,
        'country' => $country,
    ), 1, false );
}

// 送信をMUTEで判定する。印（mute_token）の有無にかかわらず同じ窓口で判定する。
// 戻り値: array( 止める理由（通すなら空文字）, 確認用の項目の状態 )。MUTE に届かないときは null。
function mute_gate( $ip, $form_type, $token, $ft ) {
    $header = static function ( $key ) {
        return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
    };
    $response = wp_remote_post( MUTE_API_BASE . '/wp/gate', array(
        'timeout' => 3,
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'd'     => mute_home_domain(),
            'ip'    => $ip,
            'form'  => $form_type,
            'token' => (string) $token,
            'ft'    => $ft,
            'skip'  => ( true === apply_filters( 'mute_skip_header_score', false ) ),
            'bh'    => mute_body_hash(),
            'h'     => array(
                'referer'        => $header( 'HTTP_REFERER' ),
                'accept_lang'    => $header( 'HTTP_ACCEPT_LANGUAGE' ),
                'content_type'   => $header( 'CONTENT_TYPE' ),
                'user_agent'     => $header( 'HTTP_USER_AGENT' ),
                'origin'         => $header( 'HTTP_ORIGIN' ),
                'sec_fetch_mode' => $header( 'HTTP_SEC_FETCH_MODE' ),
                'sec_fetch_site' => $header( 'HTTP_SEC_FETCH_SITE' ),
                'home_host'      => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
            ),
        ) ),
    ) );
    if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) return null;
    $data = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( ! is_array( $data ) ) return null;
    if ( empty( $data['block'] ) || empty( $data['reason'] ) ) return array( '', '' );
    $ft = ( isset( $data['ft'] ) && is_string( $data['ft'] ) && preg_match( '/^[mfqo]$/', $data['ft'] ) ) ? $data['ft'] : '';
    return array( sanitize_key( $data['reason'] ), $ft );
}

// 送信元IPがスパムIPとして登録されているか。エラー時は可用性優先で false。
function mute_is_spam_ip( $ip ) {
    if ( empty( $ip ) ) return false;
    $domain   = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    $response = wp_remote_get( add_query_arg( array( 'ip' => rawurlencode( $ip ), 'd' => rawurlencode( $domain ) ), MUTE_API_BASE . '/wp/ip-check' ), array(
        'timeout' => 2,
    ) );
    if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) return false;
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    return ! empty( $body['block'] );
}

// フォームの送信らしい POST か（本文がフォームの形式で、中身のある項目が2つ以上）。
function mute_looks_like_form_post() {
    $ct = isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) ) : '';
    if ( false === strpos( $ct, 'application/x-www-form-urlencoded' ) && false === strpos( $ct, 'multipart/form-data' ) ) return false;
    $filled = 0;
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only counts non-empty fields; values are not used.
    foreach ( $_POST as $v ) {
        if ( ( is_string( $v ) && '' !== trim( $v ) ) || ( is_array( $v ) && ! empty( $v ) ) ) $filled++;
        if ( $filled >= 2 ) return true;
    }
    return false;
}

// 送信に含まれる mute_token を返す。無ければ null。
function mute_posted_token() {
    return mute_posted_field( 'mute_token' );
}

// 送信に含まれる MUTE の項目を返す。無ければ null。
// Fluent Forms はフォームの全項目を data（URLエンコードした文字列）に入れて送るため、その中も見る。
function mute_posted_field( $name ) {
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reading our own fields only; each value is sanitized before use.
    if ( isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ) return sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
    if ( isset( $_POST['action'], $_POST['data'] ) && 'fluentform_submit' === $_POST['action'] && is_string( $_POST['data'] ) ) {
        parse_str( wp_unslash( $_POST['data'] ), $fields );
        if ( isset( $fields[ $name ] ) && is_string( $fields[ $name ] ) ) return sanitize_text_field( $fields[ $name ] );
    }
    if ( isset( $_POST['action'], $_POST['formData'] ) && 'nf_ajax_submit' === $_POST['action'] && is_string( $_POST['formData'] ) ) {
        $data = json_decode( wp_unslash( $_POST['formData'] ), true );
        if ( isset( $data['extra'][ $name ] ) && is_string( $data['extra'][ $name ] ) ) return sanitize_text_field( $data['extra'][ $name ] );
    }
    return null;
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
}

// ── 送信の文面の指紋 ────────────────────────────────────────────────────────────
//   いちばん長い入力欄（ふつうは本文）を、元に戻せない指紋にする。本文そのものは送らない。
define( 'MUTE_BODY_MIN_LEN', 50 );

function mute_body_hash() {
    $vals = array();
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only a one-way fingerprint of the submitted text is computed; nothing is stored or output.
    $collect = static function ( $data, $key = '' ) use ( &$collect, &$vals ) {
        if ( is_array( $data ) ) {
            foreach ( $data as $k => $v ) {
                $k = (string) $k;
                if ( '' !== $k && ( '_' === $k[0] || 0 === strpos( $k, 'mute_' ) || preg_match( '/^(hp_[0-9a-f]{10}|tk_\d{8}|action|nonce|g-recaptcha-response|h-captcha-response|cf-turnstile-response)$/', $k ) ) ) continue;
                $collect( $v, $k );
            }
        } elseif ( is_string( $data ) ) {
            $vals[] = $data;
        }
    };
    $collect( wp_unslash( $_POST ) );
    if ( isset( $_POST['action'], $_POST['data'] ) && 'fluentform_submit' === $_POST['action'] && is_string( $_POST['data'] ) ) {
        parse_str( wp_unslash( $_POST['data'] ), $fields );
        $collect( $fields );
    }
    if ( isset( $_POST['action'], $_POST['formData'] ) && 'nf_ajax_submit' === $_POST['action'] && is_string( $_POST['formData'] ) ) {
        $nf = json_decode( wp_unslash( $_POST['formData'] ), true );
        if ( is_array( $nf ) && isset( $nf['fields'] ) && is_array( $nf['fields'] ) ) {
            foreach ( $nf['fields'] as $f ) if ( is_array( $f ) && isset( $f['value'] ) && is_string( $f['value'] ) ) $vals[] = $f['value'];
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
    $text = '';
    foreach ( $vals as $v ) if ( strlen( $v ) > strlen( $text ) ) $text = $v;
    $text = str_replace( "\r\n", "\n", $text );
    if ( class_exists( 'Normalizer' ) ) {
        $n = Normalizer::normalize( $text, Normalizer::FORM_C );
        if ( false !== $n && null !== $n ) $text = $n;
    }
    $ws   = '[\s\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]';
    $text = (string) preg_replace( '/^' . $ws . '+|' . $ws . '+$/u', '', $text );
    if ( '' === $text || ! function_exists( 'mb_convert_encoding' ) ) return '';
    $units = array_values( unpack( 'v*', mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ) );
    if ( count( $units ) < MUTE_BODY_MIN_LEN ) return '';
    $fnv = static function ( $seed ) use ( $units ) {
        $h = $seed;
        foreach ( $units as $u ) { $h ^= $u; $h = ( $h * 0x01000193 ) & 0xFFFFFFFF; }
        return $h;
    };
    return 'v1:' . sprintf( '%08x%08x%x', $fnv( 0x811c9dc5 ), $fnv( ( 0x811c9dc5 ^ 0x5bf03635 ) & 0xFFFFFFFF ), count( $units ) );
}

// ── フォームの確認用の項目（mute_ft）────────────────────────────────────────────
//   対応フォームの中に、ページを作った時刻とサイトの鍵による署名を入れておく。
//   ページキャッシュに載っても動くよう、期限はキャッシュの寿命より長く取る。
define( 'MUTE_FT_MIN_SEC', 2 );
define( 'MUTE_FT_MAX_SEC', 7 * DAY_IN_SECONDS );

// 送信を受けて表示し直すフォーム（確認画面・入力エラーの画面）には、最初のページの確認用の項目を引き継ぐ。
//   同じ読み込みで表示し直すフォームは mute_carried_ticket、転送してから表示し直すフォームはクッキーで引き継ぐ。
define( 'MUTE_FT_COOKIE', 'mute_ft' );
function mute_carried_ticket( $ft = null ) {
    static $carried = '';
    if ( null !== $ft ) $carried = $ft;
    return $carried;
}
function mute_form_ticket() {
    if ( '' !== mute_carried_ticket() ) return mute_carried_ticket();
    $cookie = isset( $_COOKIE[ MUTE_FT_COOKIE ] ) && is_string( $_COOKIE[ MUTE_FT_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ MUTE_FT_COOKIE ] ) ) : '';
    if ( '' !== $cookie && '' === mute_ticket_state_of( $cookie ) ) return $cookie;
    $ts = (string) time();
    return $ts . '.' . substr( hash_hmac( 'sha256', 'mute_ft|' . $ts . '|' . mute_home_domain(), mute_site_key() ), 0, 32 );
}
function mute_form_ticket_input() {
    return '<input type="hidden" name="mute_ft" value="' . esc_attr( mute_form_ticket() ) . '">';
}
// 送信に入っていた確認用の項目を、表示し直すフォームのために覚えておく
function mute_carry_ticket( $is_page_post ) {
    $ft = (string) mute_posted_field( 'mute_ft' );
    if ( '' === $ft || '' !== mute_ticket_state_of( $ft ) ) return;
    mute_carried_ticket( $ft );
    if ( $is_page_post && ! headers_sent() ) {
        setcookie( MUTE_FT_COOKIE, $ft, array(
            'expires'  => time() + HOUR_IN_SECONDS,
            'path'     => COOKIEPATH ? COOKIEPATH : '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ) );
    }
}

// 確認用の項目の状態。問題が無ければ空文字。
function mute_ticket_state_of( $ft ) {
    if ( '' === $ft ) return 'm';
    if ( ! preg_match( '/^(\d{9,11})\.([a-f0-9]{32})$/', $ft, $m ) ) return 'f';
    $expected = substr( hash_hmac( 'sha256', 'mute_ft|' . $m[1] . '|' . mute_home_domain(), mute_site_key() ), 0, 32 );
    if ( ! hash_equals( $expected, $m[2] ) ) return 'f';
    $age = time() - (int) $m[1];
    if ( $age < MUTE_FT_MIN_SEC ) return 'q';
    if ( $age > MUTE_FT_MAX_SEC ) return 'o';
    return '';
}
function mute_form_ticket_state() {
    return mute_ticket_state_of( (string) mute_posted_field( 'mute_ft' ) );
}
// 確認用の項目に問題があれば true。
function mute_form_ticket_bad() {
    return '' !== mute_form_ticket_state();
}
// 判定に添える確認用の項目の状態。対応フォーム以外・確かめない設定のときは空文字。
function mute_form_ticket_for_gate( $form_type ) {
    if ( ! $form_type || true === apply_filters( 'mute_skip_form_ticket', false ) ) return '';
    return mute_form_ticket_state();
}

// 各フォームプラグインのフォームの中に確認用の項目を入れる。
add_filter( 'wpcf7_form_hidden_fields', 'mute_ft_cf7' );
function mute_ft_cf7( $fields ) {
    $fields['mute_ft'] = mute_form_ticket();
    return $fields;
}
add_action( 'wpforms_display_submit_before', 'mute_ft_echo' );
add_action( 'fluentform/form_element_start', 'mute_ft_echo' );
add_action( 'snow_monkey_forms/form/append', 'mute_ft_echo' );
add_action( 'frm_entry_form', 'mute_ft_echo' );
add_action( 'everest_forms_display_submit_before', 'mute_ft_echo' );
function mute_ft_echo() {
    echo mute_form_ticket_input(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in mute_form_ticket_input().
}
add_filter( 'mwform_form_end_html', 'mute_ft_append' );
add_filter( 'forminator_render_form_submit_markup', 'mute_ft_append' );
function mute_ft_append( $html ) {
    return $html . mute_form_ticket_input();
}
// Jetpack Forms はフォーム全体の HTML を渡すため、フォームの閉じタグの直前に入れる。
add_filter( 'jetpack_contact_form_html', 'mute_ft_jetpack' );
function mute_ft_jetpack( $html ) {
    $pos = strripos( (string) $html, '</form>' );
    return false === $pos ? $html : substr_replace( $html, mute_form_ticket_input(), $pos, 0 );
}
// Kadence Blocks のフォーム（Form・Advanced Form）も、ブロックの HTML のフォームの閉じタグの直前に入れる。
add_filter( 'render_block_kadence/form', 'mute_ft_jetpack' );
add_filter( 'render_block_kadence/advanced-form', 'mute_ft_jetpack' );
// SureForms・JetFormBuilder は、フォームの中で呼ばれるフックで入れる。
add_action( 'srfm_after_field_content', 'mute_ft_echo' );
// JetFormBuilder 自身の同じフックに値を返さないものがあり、先に入れると消されるため後から入れる。
add_filter( 'jet-form-builder/before-end-form', 'mute_ft_append', 99 );
// MetForm はフォームをブラウザ側で組み立てるため、送信の直前に確認用の項目を入れる。
add_action( 'wp_enqueue_scripts', 'mute_ft_metform' );
function mute_ft_metform() {
    if ( ! defined( 'METFORM_VERSION' ) ) return;
    wp_register_script( 'mute-ft', false, array(), MUTE_VERSION, array( 'in_footer' => true ) );
    wp_enqueue_script( 'mute-ft' );
    wp_add_inline_script( 'mute-ft', '(function(){var v=' . wp_json_encode( mute_form_ticket() ) . ';'
        . 'function a(){document.querySelectorAll(".mf-form-wrapper form").forEach(function(f){'
        . 'if(f.querySelector("input[name=mute_ft]"))return;var i=document.createElement("input");'
        . 'i.type="hidden";i.name="mute_ft";i.value=v;f.appendChild(i);});}'
        . 'document.addEventListener("click",a,true);document.addEventListener("submit",a,true);'
        . 'if(document.readyState!=="loading")a();else document.addEventListener("DOMContentLoaded",a);})();' );
}

// Ninja Forms は入力欄ではなく独自の形式で送るため、送信の直前に確認用の項目を添える。
add_action( 'wp_enqueue_scripts', 'mute_ft_ninja' );
function mute_ft_ninja() {
    if ( ! class_exists( 'Ninja_Forms' ) ) return;
    wp_register_script( 'mute-ft-nf', false, array(), MUTE_VERSION, array( 'in_footer' => true ) );
    wp_enqueue_script( 'mute-ft-nf' );
    wp_add_inline_script( 'mute-ft-nf', '(function(){var v=' . wp_json_encode( mute_form_ticket() ) . ',d=0;'
        . 'function a(){if(d||!window.nfRadio)return d;d=1;nfRadio.channel("forms").on("before:submit",function(m){'
        . 'var x=m&&m.get&&m.get("extra");if(x)x.mute_ft=v;});return 1;}'
        . 'if(!a()){var n=0,t=setInterval(function(){if(a()||++n>300)clearInterval(t);},100);'
        . '["pointerdown","keydown","focusin","touchstart"].forEach(function(e){document.addEventListener(e,a,true);});}})();' );
}

// Elementor Forms はフォームの HTML が使い回されることがあるため、表示のたびに確認用の項目を入れる。
add_action( 'wp_enqueue_scripts', 'mute_ft_elementor' );
function mute_ft_elementor() {
    if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) return;
    wp_register_script( 'mute-ft-el', false, array(), MUTE_VERSION, array( 'in_footer' => true ) );
    wp_enqueue_script( 'mute-ft-el' );
    wp_add_inline_script( 'mute-ft-el', '(function(){var v=' . wp_json_encode( mute_form_ticket() ) . ';'
        . 'function a(){document.querySelectorAll("form.elementor-form").forEach(function(f){'
        . 'if(f.querySelector("input[name=mute_ft]"))return;var i=document.createElement("input");'
        . 'i.type="hidden";i.name="mute_ft";i.value=v;f.appendChild(i);});}'
        . 'document.addEventListener("click",a,true);document.addEventListener("submit",a,true);'
        . 'if(document.readyState!=="loading")a();else document.addEventListener("DOMContentLoaded",a);})();' );
}

// Spectra のフォームは入力欄の値だけを送るため、送信の直前に MUTE の項目を添える。
add_action( 'wp_enqueue_scripts', 'mute_ft_spectra' );
function mute_ft_spectra() {
    if ( ! defined( 'UAGB_VER' ) ) return;
    wp_register_script( 'mute-ft-sp', false, array(), MUTE_VERSION, array( 'in_footer' => true ) );
    wp_enqueue_script( 'mute-ft-sp' );
    wp_add_inline_script( 'mute-ft-sp', '(function(){var v=' . wp_json_encode( mute_form_ticket() ) . ',f=window.fetch;if(!f)return;'
        . 'window.fetch=function(u,o){try{var b=o&&o.body;if(b instanceof URLSearchParams&&b.get("action")==="uagb_process_forms"){'
        . 'var m=document.querySelector(\'[name="uagb-form-\'+b.get("block_id")+\'"] input[name=mute_token]\');'
        . 'if(m&&!b.has("mute_token"))b.append("mute_token",m.value);if(!b.has("mute_ft"))b.append("mute_ft",v);}}catch(e){}'
        . 'return f.apply(this,arguments);};})();' );
}

// FormLayer のフォームは置き方が色々あるため、表示のたびに確認用の項目を入れる。
add_action( 'wp_enqueue_scripts', 'mute_ft_formlayer' );
function mute_ft_formlayer() {
    if ( ! defined( 'FORMLAYER_VERSION' ) ) return;
    wp_register_script( 'mute-ft-fl', false, array(), MUTE_VERSION, array( 'in_footer' => true ) );
    wp_enqueue_script( 'mute-ft-fl' );
    wp_add_inline_script( 'mute-ft-fl', '(function(){var v=' . wp_json_encode( mute_form_ticket() ) . ';'
        . 'function a(){document.querySelectorAll("form.formlayer-form").forEach(function(f){'
        . 'if(f.querySelector("input[name=mute_ft]"))return;var i=document.createElement("input");'
        . 'i.type="hidden";i.name="mute_ft";i.value=v;f.appendChild(i);});}'
        . 'document.addEventListener("click",a,true);document.addEventListener("submit",a,true);'
        . 'if(document.readyState!=="loading")a();else document.addEventListener("DOMContentLoaded",a);})();' );
}

// 直接送信の判定に対応しているフォームか。対応していれば種類を返す（'cf7' / 'wpforms' / 'mwwpform' / 'fluentform' / 'forminator' / 'snowmonkey' / 'metform' / 'ninja' / 'formidable' / 'everest' / 'jetpack' / 'elementor' / 'kadence' / 'spectra' / 'sureforms' / 'formlayer' / 'jetform'）。
function mute_direct_form_type( $req_path ) {
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Only detects which form plugin a public POST is for.
    $cf7 = '#/contact-form-7/v\d+/contact-forms/\d+/feedback#';
    if ( $req_path && preg_match( $cf7, $req_path ) ) return 'cf7';
    if ( isset( $_GET['rest_route'] )
         && is_string( $_GET['rest_route'] )
         && preg_match( $cf7, sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) ) ) return 'cf7';
    if ( ! empty( $_POST['_wpcf7'] ) ) return 'cf7';
    if ( isset( $_POST['wpforms'] ) && is_array( $_POST['wpforms'] ) && ! empty( $_POST['wpforms']['id'] ) ) return 'wpforms';
    if ( ! empty( $_POST['mw-wp-form-form-id'] ) ) return 'mwwpform';
    if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'fluentform_submit' === $_POST['action'] ) return 'fluentform';
    if ( isset( $_POST['action'] ) && 'forminator_submit_form_custom-forms' === $_POST['action'] && ! empty( $_POST['form_id'] ) ) return 'forminator';
    if ( isset( $_POST['snow-monkey-forms-meta'] ) && is_array( $_POST['snow-monkey-forms-meta'] ) ) return 'snowmonkey';
    if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'nf_ajax_submit' === $_POST['action'] && isset( $_POST['formData'] ) ) return 'ninja';
    if ( isset( $_POST['frm_action'] ) && 'create' === $_POST['frm_action'] && ! empty( $_POST['form_id'] )
         && isset( $_POST['item_meta'] ) && is_array( $_POST['item_meta'] ) ) return 'formidable';
    if ( isset( $_POST['everest_forms'] ) && is_array( $_POST['everest_forms'] ) && ! empty( $_POST['everest_forms']['id'] ) ) return 'everest';
    $jp_action = '';
    if ( isset( $_POST['action'] ) ) {
        $jp_action = sanitize_text_field( wp_unslash( $_POST['action'] ) );
    } elseif ( wp_doing_ajax() && isset( $_GET['action'] ) ) {
        $jp_action = sanitize_text_field( wp_unslash( $_GET['action'] ) );
    }
    if ( 'grunion-contact-form' === $jp_action && isset( $_POST['contact-form-id'] ) ) return 'jetpack';
    if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'elementor_pro_forms_send_form' === $_POST['action']
         && ! empty( $_POST['form_id'] ) ) return 'elementor';
    if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'kb_process_ajax_submit' === $_POST['action']
         && ! empty( $_POST['_kb_form_id'] ) ) return 'kadence';
    if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'kb_process_advanced_form_submit' === $_POST['action']
         && ! empty( $_POST['_kb_adv_form_id'] ) ) return 'kadence';
    if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'uagb_process_forms' === $_POST['action']
         && ! empty( $_POST['block_id'] ) ) return 'spectra';
    if ( wp_doing_ajax() && isset( $_POST['action'] ) && 'formlayer_submit_form' === $_POST['action']
         && ! empty( $_POST['form_id'] ) ) return 'formlayer';
    if ( ! empty( $_POST['_jet_engine_booking_form_id'] ) && isset( $_REQUEST['method'] )
         && in_array( $_REQUEST['method'], array( 'ajax', 'reload' ), true ) ) return 'jetform';
    $sureforms = '#/sureforms/v1/submit-form#';
    if ( $req_path && preg_match( $sureforms, $req_path ) ) return 'sureforms';
    if ( isset( $_GET['rest_route'] )
         && is_string( $_GET['rest_route'] )
         && preg_match( $sureforms, sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) ) ) return 'sureforms';
    $metform = '#/metform/v1/entries/insert/\d+#';
    if ( $req_path && preg_match( $metform, $req_path ) ) return 'metform';
    if ( isset( $_GET['rest_route'] )
         && is_string( $_GET['rest_route'] )
         && preg_match( $metform, sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) ) ) return 'metform';
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
    return '';
}

// 送信を止めて終える。同じ回線を使う人が止まることがある理由（spam_ip）では、
// 「送信完了」と見せずに別の回線を案内する。フォームごとに、そのフォームが表示できる形で返す。
function mute_stop_submission( $reason, $form_type, $req_path ) {
    if ( 'spam_ip' === $reason ) {
        $msg = __( 'Messages cannot be sent from this network. Please try again from a different connection (such as a mobile network).', 'mute-spam-blocker' );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only detects whether this is a REST request.
        $is_rest = isset( $_GET['rest_route'] ) || ( $req_path && false !== strpos( $req_path, '/' . trim( rest_get_url_prefix(), '/' ) . '/' ) );
        if ( 'cf7' === $form_type && $is_rest ) {
            wp_send_json( array( 'status' => 'aborted', 'message' => $msg, 'invalid_fields' => array(), 'posted_data_hash' => '' ), 200 );
        }
        if ( 'snowmonkey' === $form_type && $is_rest ) {
            // Snow Monkey Forms は JSON の文字列をもう一度 JSON にして返す形
            wp_send_json( wp_json_encode( array(
                'method'   => 'systemerror',
                'data'     => array(),
                'controls' => array(),
                'action'   => '',
                'message'  => '<div class="smf-system-error-content">' . esc_html( $msg ) . '</div>',
            ) ), 200 );
        }
        if ( 'metform' === $form_type && $is_rest ) {
            wp_send_json( array( 'status' => 0, 'error' => array( $msg ), 'data' => array( 'message' => '' ) ), 200 );
        }
        if ( 'sureforms' === $form_type && $is_rest ) {
            wp_send_json_error( array( 'message' => $msg ), 200 );
        }
        if ( wp_doing_ajax() ) {
            switch ( $form_type ) {
                case 'wpforms':
                    wp_send_json_error( $msg, 200 );
                    break;
                case 'fluentform':
                    wp_send_json( array( 'errors' => array( 'restricted' => array( $msg ) ) ), 422 );
                    break;
                case 'forminator':
                    wp_send_json_error( array( 'message' => $msg, 'success' => false, 'notice' => 'error', 'errors' => array() ), 200 );
                    break;
                case 'ninja':
                    wp_send_json( array( 'data' => array(), 'errors' => array( 'form' => array( 'mute' => esc_html( $msg ) ) ), 'debug' => array() ), 200 );
                    break;
                case 'formidable':
                    // Formidable は応答を文字として受け取り、自分で JSON として読む
                    status_header( 200 );
                    header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
                    echo wp_json_encode( array( 'errors' => array( 'spam' => esc_html( $msg ) ), 'error_message' => '<div class="frm_error_style" role="alert">' . esc_html( $msg ) . '</div>', 'content' => '', 'pass' => false ) );
                    exit;
                case 'everest':
                    wp_send_json_error( array( 'message' => esc_html( $msg ), 'error' => array() ), 200 );
                    break;
                case 'elementor':
                    wp_send_json_error( array( 'message' => $msg, 'errors' => array(), 'data' => array() ), 200 );
                    break;
                case 'kadence':
                    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only picks the message style for the form type.
                    $kb_class = ( isset( $_POST['action'] ) && 'kb_process_advanced_form_submit' === $_POST['action'] ) ? 'kb-adv-form-message kb-adv-form-warning' : 'kadence-blocks-form-message kadence-blocks-form-warning';
                    wp_send_json_error( array( 'html' => '<div class="' . $kb_class . '">' . esc_html( $msg ) . '</div>', 'console' => '', 'message' => $msg, 'headers_sent' => false ), 200 );
                    break;
                case 'spectra':
                    // Spectra は文言を受け取れないため、サイトで設定された「送信失敗」の表示を出す
                    wp_send_json_error( 400, 200 );
                    break;
                case 'formlayer':
                    wp_send_json_error( array( 'message' => $msg ), 200 );
                    break;
                case 'jetform':
                    wp_send_json( array( 'status' => 'failed', 'message' => '<div class="jet-form-builder-message jet-form-builder-message--error">' . esc_html( $msg ) . '</div>' ), 200 );
                    break;
            }
        }
        // ページごと送るフォームは、案内のページを出す（戻るリンクつき）
        if ( ! wp_doing_ajax() && ! $is_rest && ! wp_is_json_request() ) {
            wp_die( esc_html( $msg ), '', array( 'response' => 200, 'back_link' => true ) );
        }
    }
    status_header( 200 );
    exit;
}

add_action( 'init', 'mute_check_direct_post' );
function mute_check_direct_post() {
    // このハンドラは公開POST（CF7・コメント等 “MUTE が発行していない他者フォーム”）を
    // 傍受してボットを判定する処理。正規送信にはサイト発行の nonce が存在しないため、
    // WP 標準 nonce 検証は適用不可。真正性は mute_token + サーバ側 /verify で担保する。
    // よって NonceVerification 系は本関数内でのみ抑制する（挙動は不変）。
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Public interceptor of third-party form POSTs; no site-issued nonce exists. Authenticity is enforced via mute_token + server-side /verify.

    // POSTリクエスト以外は対象外
    if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) return;

    $token = mute_posted_token();

    // ── WP本体・管理系のPOSTは一切触らない ─────────────────────────
    // 管理画面のPOSTは触らない。ただし admin-ajax.php では is_admin() も true になるため、
    // ここで一括除外すると admin-ajax 経由で送信するフォームプラグイン
    // （WPForms / Ninja Forms / Elementor Forms / Forminator など）が
    // まるごと保護対象から外れてしまう。
    if ( is_admin() && ! wp_doing_ajax() ) return;               // 管理画面（ajaxを除く）
    if ( mute_is_site_staff() ) return;                          // サイトの運営者（投稿を編集できる人）の送信

    if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {           // REST（定数が定義済みの場合）
        if ( null === $token ) return;
    }
    if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) return; // XML-RPC
    if ( defined( 'DOING_CRON' ) && DOING_CRON ) return;         // WP-Cron
    if ( isset( $_POST['wp-submit'] ) ) return;                  // ログイン等のWPコアフォーム

    $req_path = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );

    // ── 対応フォームへのトークン無しの送信 ──
    $form_type = mute_direct_form_type( $req_path );
    if ( $form_type && null === $token ) {
        $ip = mute_client_ip();
        $blocking = mute_is_blocking_enabled();
        if ( $blocking || mute_is_observing() ) {
            $ft  = mute_form_ticket_for_gate( $form_type );
            $res = mute_gate( $ip, $form_type, null, $ft );
            if ( null === $res ) {
                // MUTE に届かないときは、確認用の項目だけで判定する
                $res = array( '' !== $ft ? $form_type . '_direct_post' : '', $ft );
            }
            list( $reason, $ft ) = $res;
            if ( $reason && ! $blocking ) {
                mute_report_miss( $ip, $reason, $ft );
            } elseif ( $reason ) {
                mute_report_block( $ip, $reason, $ft );
                mute_stop_submission( $reason, $form_type, $req_path );
            }
        }
        if ( 'cf7' === $form_type && $ip ) {
            mute_queue_spam_ip_report( $ip, 'cf7_token_missing' );
        }
        return;
    }

    // admin-ajax は「MUTEが発行したトークンを伴う送信」だけを検証対象にする。
    if ( wp_doing_ajax() && null === $token ) return;

    if ( isset( $_GET['rest_route'] ) ) {                        // ?rest_route= 形式のREST
        // Plain permalinkサイトのREST APIでも、mute_tokenが無ければ従来通りスルー
        if ( null === $token ) return;
    }
    if ( $req_path ) {
        $rest_prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/'; // 通常 /wp-json/
        if ( strpos( $req_path, $rest_prefix ) !== false ) {         // /wp-json/（サブディレクトリ含む）
            // REST APIパスでも、mute_tokenが無ければ従来通りスルー
            if ( null === $token ) return;
        }
        if ( strpos( $req_path, 'wp-comments-post.php' ) !== false ) return; // コメント投稿
        if ( strpos( $req_path, 'wp-login.php' ) !== false )         return; // ログイン
        if ( strpos( $req_path, 'xmlrpc.php' ) !== false )           return; // XML-RPC
        if ( strpos( $req_path, 'wp-cron.php' ) !== false )          return; // Cron
    }

    // WooCommerce有効時は一律除外（init時点ではis_checkout()/is_cart()が使えないため）
    if ( function_exists( 'WC' ) ) {
        // WooCommerce有効サイトでも、mute_tokenが無ければ従来通り一律除外
        if ( null === $token ) return;
    }

    // ── 肝：MUTEのトークン欄が無い送信はMUTE対象外。一切触らない ──
    //   client.jsは保護対象フォームにのみ mute_token(hidden) を差し込む（worker.js 1956–1961行）。
    //   欄が無い＝MUTE非関与のフォーム、またはトークン未発行（API障害等）のため、
    //   可用性優先（fail-open）でスルーする。これによりコメント・他フォーム・RESTを壊さない。
    //   ただし、スパムIPからの送信はトークンの有無にかかわらず止める（ログイン中のユーザーは対象外）。
    if ( null === $token ) {
        if ( ! mute_looks_like_form_post() ) return;
        if ( ! is_user_logged_in() && mute_is_blocking_enabled() ) {
            $ip = mute_client_ip();
            if ( mute_is_spam_ip( $ip ) ) {
                mute_report_block( $ip, 'spam_ip' );
                mute_stop_submission( 'spam_ip', mute_direct_form_type( $req_path ), $req_path );
            }
        } elseif ( ! is_user_logged_in() && mute_is_observing() ) {
            $ip = mute_client_ip();
            if ( mute_is_spam_ip( $ip ) ) mute_report_miss( $ip, 'spam_ip' );
        }
        return;
    }

    // ── ここから先は「MUTE保護フォームからの送信」とみなしトークンを検証 ──
    $ip    = mute_client_ip();

    // 判定（タイムアウト・エラー時は通す）
    $res = mute_gate( $ip, $form_type, $token, mute_form_ticket_for_gate( $form_type ) );
    list( $reason, $ft ) = ( null === $res ) ? array( '', '' ) : $res;
    if ( '' !== $reason ) {
        // 遮断はブロックが有効なときのみ。
        if ( mute_is_blocking_enabled() ) {
            mute_report_block( $ip, $reason, $ft ); // IPの通知を兼ねる
            mute_stop_submission( $reason, $form_type, $req_path );
        }
        if ( mute_is_observing() ) {
            mute_report_miss( $ip, $reason, $ft ); // IPの通知を兼ねる
            return;
        }

        // WP-Cronでバックグラウンド実行（フォーム送信レスポンスに影響しない）
        mute_queue_spam_ip_report( $ip );
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
}
