<?php
/**
 * Plugin Name: MUTE – Contact Form Spam Blocker Without CAPTCHA
 * Plugin URI:  https://mute-it.com/en/
 * Description: Automatically blocks spam from contact forms. No CAPTCHA. No friction. Just one script.
 * Version:     1.2.2
 * Author:      Ryu-Raku Inc.
 * Author URI:  https://www.ryu-raku.co.jp/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mute-spam-blocker
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'MUTE_VERSION',    '1.2.2' );
define( 'MUTE_API_BASE',   'https://api.mute-it.com' );
define( 'MUTE_VERIFY_URL', MUTE_API_BASE . '/verify' );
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


add_action( 'wp_enqueue_scripts', 'mute_enqueue_script' );
function mute_enqueue_script() {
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
    $response = wp_remote_get( $url, array(
        'timeout' => $timeout,
        'headers' => array( 'Origin' => get_site_url() ),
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

    // フロント側のPOST処理から呼ばれるため、管理画面より短いタイムアウトを使う。
    // この関数は「これから遮断しようとしている（＝Bot確定の）リクエスト」でのみ
    // 評価されるので、正規ユーザーの送信が待たされることはない。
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
    set_transient( MUTE_STATUS_TRANSIENT, $enabled ? '1' : '0', MUTE_STATUS_CACHE_TTL );
    return $enabled;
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

register_uninstall_hook( __FILE__, 'mute_uninstall' );
function mute_uninstall() {
    delete_transient( MUTE_STATUS_TRANSIENT );
    delete_transient( MUTE_STATUS_STR_TRANSIENT );
    // 利用開始まわりで使う一時データも残さない。
    delete_transient( 'mute_register_challenge' );
    delete_option( 'mute_activation_redirect' );
}

// ── MUTEが差し込んだフィールドを $_POST から取り除く ──────────────────────────
//   client.js はフォームに mute_token とハニーポット（hp_xxxxxxxxxx / tk_YYYYMMDD）を
//   hidden で差し込む。これらはMUTEの照合にしか使わないが、$_POST に残ったままだと
//   フォームプラグイン側の「全項目をメールに出力する」機能（Snow Monkey Forms の
//   {all-fields} など）に拾われ、管理者への通知メールにも、お客様への自動返信メールにも
//   意味不明なフィールドが並んでしまう。
//   照合を行う mute_check_direct_post（優先度10）のあと、フォームプラグインが
//   POSTを処理する前（優先度11）に取り除く。
add_action( 'init', 'mute_strip_own_fields', 11 );
function mute_strip_own_fields() {
    if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
        return;
    }
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- Removing our own fields only; no data is read or acted upon.
    foreach ( array_keys( $_POST ) as $key ) {
        if ( 'mute_token' === $key
             || preg_match( '/^hp_[0-9a-f]{10}$/', $key )
             || preg_match( '/^tk_\d{8}$/', $key ) ) {
            unset( $_POST[ $key ] );
            unset( $_REQUEST[ $key ] );
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing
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
    $mofile = plugin_dir_path( __FILE__ ) . 'languages/mute-spam-blocker-' . determine_locale() . '.mo';
    if ( is_readable( $mofile ) ) {
        load_textdomain( 'mute-spam-blocker', $mofile );
    }
    // 配信ぶんも読む（同梱に無い文言はこちらで補われる）
    load_plugin_textdomain( 'mute-spam-blocker', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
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
    if ( ! isset( $_GET['mute_challenge'] ) ) { return; }
    $code = get_transient( 'mute_register_challenge' );
    // キャッシュプラグインやCDNに載ると、古い合言葉が返って確認に失敗する。
    nocache_headers();
    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'X-Robots-Tag: noindex' );
    if ( $code ) {
        echo 'MUTE-OK:' . esc_html( $code );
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

// バックグラウンドでスパムIPを報告するWP-Cronイベント
add_action( 'mute_report_spam_ip_event', 'mute_report_spam_ip' );
function mute_report_spam_ip( $ip ) {
    if ( empty( $ip ) ) return;
    $domain = wp_parse_url( home_url(), PHP_URL_HOST );
    wp_remote_post( MUTE_API_BASE . '/report-spam-ip', array(
        'timeout' => 5,
        'body'    => json_encode( array( 'ip' => $ip, 'domain' => $domain ) ),
        'headers' => array( 'Content-Type' => 'application/json' ),
    ) );
}

// 送信元のIP。X-Forwarded-For は複数のIPが並ぶことがあるため先頭のみ使う。
function mute_client_ip() {
    $raw = sanitize_text_field( wp_unslash(
        $_SERVER['HTTP_CF_CONNECTING_IP']
        ?? $_SERVER['HTTP_X_FORWARDED_FOR']
        ?? $_SERVER['REMOTE_ADDR']
        ?? ''
    ) );
    $parts = explode( ',', $raw );
    return trim( $parts[0] );
}

// 遮断した送信をMUTEに記録する。遮断する直前にのみ呼ぶこと。
function mute_report_block( $ip, $reason ) {
    if ( empty( $ip ) ) return;
    $domain  = wp_parse_url( home_url(), PHP_URL_HOST );
    $ua      = isset( $_SERVER['HTTP_USER_AGENT'] )   ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : '';
    $country = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) ) : '';
    wp_remote_post( MUTE_API_BASE . '/report-spam-ip', array(
        'timeout' => 3,
        'body'    => wp_json_encode( array(
            'ip'      => $ip,
            'domain'  => $domain,
            'blocked' => true,
            'reason'  => $reason,
            'ua'      => $ua,
            'country' => $country,
        ) ),
        'headers' => array( 'Content-Type' => 'application/json' ),
    ) );
}

// トークンを照合する。戻り値: 'ok'（通す）/ 'ng'（不正）/ 'spam_ip'（スパムIPからの送信）
function mute_verify_token( $token, $ip = '' ) {
    if ( empty( $token ) ) return 'ng';
    $url = MUTE_VERIFY_URL . '?token=' . rawurlencode( $token );
    if ( $ip ) $url .= '&ip=' . rawurlencode( $ip );
    $response = wp_remote_get( $url, array(
        'timeout' => 3,
    ) );
    // タイムアウト・エラー時は可用性優先で通す
    if ( is_wp_error( $response ) ) return 'ok';
    if ( wp_remote_retrieve_response_code( $response ) !== 200 ) return 'ok';
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( isset( $body['ok'] ) && $body['ok'] === true ) return 'ok';
    return ( isset( $body['r'] ) && 'spam_ip' === $body['r'] ) ? 'spam_ip' : 'ng';
}

// 送信元IPがスパムIPとして登録されているか。エラー時は可用性優先で false。
function mute_is_spam_ip( $ip ) {
    if ( empty( $ip ) ) return false;
    $domain   = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    $response = wp_remote_get( add_query_arg( array( 'ip' => rawurlencode( $ip ), 'd' => rawurlencode( $domain ) ), MUTE_API_BASE . '/wp/ip-check' ), array(
        'timeout' => 3,
    ) );
    if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) return false;
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    return ! empty( $body['block'] );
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

    // ── WP本体・管理系のPOSTは一切触らない ─────────────────────────
    // 管理画面のPOSTは触らない。ただし admin-ajax.php では is_admin() も true になるため、
    // ここで一括除外すると admin-ajax 経由で送信するフォームプラグイン
    // （WPForms / Ninja Forms / Elementor Forms / Forminator など）が
    // まるごと保護対象から外れてしまう。
    if ( is_admin() && ! wp_doing_ajax() ) return;               // 管理画面（ajaxを除く）

    // admin-ajax は「MUTEが発行したトークンを伴う送信」だけを検証対象にする。
    // 他プラグインのajax（カート更新・検索サジェスト・自動保存など）には一切触らない。
    if ( wp_doing_ajax() && ! isset( $_POST['mute_token'] ) ) return;
    if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {           // REST（定数が定義済みの場合）
        // REST APIリクエストでも、mute_tokenが無ければ従来通りスルー（Gutenberg等を壊さない）
        // mute_tokenが有る = CF7等のMUTE対応フォーム送信 → 下の検証に進む
        if ( ! isset( $_POST['mute_token'] ) ) return;
    }
    if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) return; // XML-RPC
    if ( defined( 'DOING_CRON' ) && DOING_CRON ) return;         // WP-Cron
    if ( isset( $_POST['wp-submit'] ) ) return;                  // ログイン等のWPコアフォーム

    // initフック時点ではREST_REQUEST定数が未定義のため、URLでもREST API等を検出して除外。
    // $req_path は対策C（CF7 feedback検出）でも使うため、rest_routeチェックより前で算出する。
    $req_path = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );

    // ── 対策C: CF7 feedbackエンドポイントへのtoken省略POSTを検出・IP通知（fail-open維持） ──
    //   このコードは「観測とIP蓄積」のみ。リクエストは止めない（return / exit しない）。
    //   目的: 1回目のスパムは通るが、IPを記録することで2回目以降を全契約サイトで防御可能にする。
    //   MUTE APIダウン時も、report-spam-ipへの通知が失敗するだけでCF7送信自体には影響しない。
    $is_cf7_feedback = false;
    // Pretty Permalink経路: /wp-json/contact-form-7/v*/contact-forms/*/feedback
    // 多言語プレフィックス（/ja/, /en/等）にも対応するため部分一致で判定
    if ( $req_path && preg_match( '#/contact-form-7/v\d+/contact-forms/\d+/feedback#', $req_path ) ) {
        $is_cf7_feedback = true;
    }
    // Plain Permalink経路: ?rest_route=/contact-form-7/v*/contact-forms/*/feedback
    // $_GET['rest_route'] は配列で来る攻撃を考慮し、is_string ガードを入れる（PHP 8 で TypeError回避）
    if ( isset( $_GET['rest_route'] )
         && is_string( $_GET['rest_route'] )
         && preg_match( '#/contact-form-7/v\d+/contact-forms/\d+/feedback#', sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) ) ) {
        $is_cf7_feedback = true;
    }
    if ( $is_cf7_feedback && ! isset( $_POST['mute_token'] ) ) {
        // フォームページを踏まずに直接POSTしているボットの可能性が高い。
        // IP情報をMUTE本体に通知し、spam_ip KVに蓄積させる（通知は判定の後で行う）。
        $ip = mute_client_ip();

        // ── ヘッダー検証 + UA判定スコアリング（v1.0.11・タイプ2 Bot対策）──
        //   対象は tokenless の CF7 feedback 直POST のみ（正規送信は client.js が
        //   mute_token を注入するためこのブロックに到達しない＝誤ブロックしない）。
        $header_score = 0;
        $home_host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        $referer      = isset( $_SERVER['HTTP_REFERER'] )         ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) )         : '';
        $accept_lang  = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';
        $content_type = isset( $_SERVER['CONTENT_TYPE'] )         ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) )         : '';
        $user_agent   = isset( $_SERVER['HTTP_USER_AGENT'] )      ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )      : '';

        // Referer 判定はホスト単位で比較し、www の有無を正規化する（v1.0.14改善）。
        //   旧実装は strpos( $referer, $home_host ) の部分一致だったため、
        //   home_url() が www 付き・実アクセスが www 無し（またはその逆）の環境で
        //   正規ユーザーに加点してしまっていた。あわせて
        //   https://evil.example/?ref=home_host のような文字列一致の抜けも塞ぐ。
        //   URLとして解釈できない Referer は従来どおり部分一致でフォールバック判定。
        if ( empty( $referer ) ) {
            $header_score++;
        } elseif ( $home_host !== '' ) {
            $referer_host = (string) wp_parse_url( $referer, PHP_URL_HOST );
            if ( $referer_host !== '' ) {
                $normalize = static function ( $host ) {
                    return preg_replace( '/^www\./i', '', strtolower( $host ) );
                };
                if ( $normalize( $referer_host ) !== $normalize( $home_host ) ) {
                    $header_score++;
                }
            } elseif ( strpos( $referer, $home_host ) === false ) {
                $header_score++;
            }
        }
        if ( empty( $accept_lang ) )                                  $header_score++;
        if ( stripos( $content_type, 'application/json' ) !== false ) $header_score += 2;

        // UAブラックリスト判定（worker.js の UA_BLACKLIST_PATTERNS と必ず同期すること）
        $ua_blacklist = array(
            '/auto-former/i',
            // HTTPライブラリ直叩きBot（タイプ2）
            '/python-requests/i',
            '/python-urllib/i',
            '/^python\//i',
            '/^curl\//i',
            '/^wget\//i',
            '/^go-http-client\//i',
            '/^java\//i',
            '/^php\//i',
            '/^ruby/i',
            '/^perl/i',
            '/scrapy/i',
            '/^axios\//i',
            '/^node-fetch\//i',
            '/^okhttp\//i',
            // ヘッドレスブラウザ/自動化フレームワーク（タイプ3）
            // headless[-]?chrome: "HeadlessChrome" と "headless-chrome" の両表記に対応
            '/headless[-]?chrome/i',
            '/phantomjs/i',
            '/^selenium/i',
            '/puppeteer/i',
            '/playwright/i',
            '/nightmare/i',
            '/electron\/\d+/i',
        );
        foreach ( $ua_blacklist as $pattern ) {
            if ( preg_match( $pattern, $user_agent ) ) {
                $header_score += 2;
                break;
            }
        }

        // ── Origin / Sec-Fetch ヘッダー検査（v1.0.14追加）──
        $origin         = isset( $_SERVER['HTTP_ORIGIN'] )         ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) )         : '';
        $sec_fetch_mode = isset( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ) : '';
        $sec_fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';

        // Origin: RFC 6454 に基づき、全ブラウザが POST 時に必ず送信する（IE11含む）。
        // ブラウザ側の対応バージョン差が存在しないため、単独で最も信頼できる指標。
        // 未送信 = ブラウザ以外からの直接POST とほぼ断定できる → 配点 +2。
        if ( empty( $origin ) ) $header_score += 2;

        // Sec-Fetch: 送信するブラウザは Mode/Site の両方を送り、非対応ブラウザは
        // 両方とも送らない。よって2ヘッダーは独立した証拠ではなく、
        // 各+1 とすると同一事実の二重計上になる（合算して +1 とする）。
        //
        // 【重要】fetch API 対応と Sec-Fetch 対応は時期が異なる。
        //   fetch:     Safari 10.1(2017) / Firefox 39(2015) 〜
        //   Sec-Fetch: Safari 16.4(2023) / Firefox 90(2021) / Chrome 76 / Edge 79 〜
        // Safari 10.1〜16.3 や Firefox 39〜89 は、CF7 の fetch 送信で REST API パスに
        // 正常到達しつつ Sec-Fetch を送らない（iOS15止まりの端末・アプリ内WebView等）。
        // client.js が動かず mute_token 欠落のまま来た正規ユーザーを誤爆させないため、
        // Sec-Fetch 欠落だけでは閾値(3点)に到達させない配点にしている。
        if ( empty( $sec_fetch_mode ) && empty( $sec_fetch_site ) ) $header_score++;

        // 緊急避難用フック。ヘッドレス構成や外部システムからの CF7 REST 直POST 等、
        // ブラウザ以外の正規送信がある環境ではこのスコアリングを無効化できる。
        if ( true === apply_filters( 'mute_skip_header_score', false ) ) {
            $header_score = 0;
        }

        // スコア3点以上＝明白なBot → 1通目から遮断（403ではなく200でBotを混乱させる）。
        // 3点未満は exit せず、上のIP通報のみ行って CF7 の通常処理に進む（fail-open維持）。
        //
        // 【重要】遮断は mute_is_blocking_enabled() が true のときだけ行う。
        //   無料枠の超過後・退会後・未登録のサイトでは exit せず素通しさせる。
        //   スコア判定と上のIP通報はステータスに関わらず実行するため、
        //   無課金サイトからのスパムIP収集は従来どおり継続する。
        //   mute_is_blocking_enabled() をこの位置（スコア3点以上＝Bot確定後）で
        //   呼ぶことで、正規ユーザーの送信にAPI往復のレイテンシを乗せない。
        if ( $header_score >= 3 && mute_is_blocking_enabled() ) {
            mute_report_block( $ip, 'cf7_direct_post' ); // IPの通知を兼ねる
            status_header( 200 );
            exit;
        }

        // スパムIPからの送信も止める。
        if ( mute_is_blocking_enabled() && mute_is_spam_ip( $ip ) ) {
            mute_report_block( $ip, 'spam_ip' );
            status_header( 200 );
            exit;
        }

        if ( $ip ) {
            if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
                $domain = wp_parse_url( home_url(), PHP_URL_HOST );
                wp_remote_post( MUTE_API_BASE . '/report-spam-ip', array(
                    'timeout'  => 1,
                    'blocking' => false,
                    'body'     => json_encode( array(
                        'ip'     => $ip,
                        'domain' => $domain,
                        'reason' => 'cf7_token_missing', // 分類のため付与
                    ) ),
                    'headers'  => array( 'Content-Type' => 'application/json' ),
                ) );
            } elseif ( ! wp_next_scheduled( 'mute_report_spam_ip_event', array( $ip ) ) ) {
                wp_schedule_single_event( time(), 'mute_report_spam_ip_event', array( $ip ) );
            }
        }
    }

    if ( isset( $_GET['rest_route'] ) ) {                        // ?rest_route= 形式のREST
        // Plain permalinkサイトのREST APIでも、mute_tokenが無ければ従来通りスルー
        if ( ! isset( $_POST['mute_token'] ) ) return;
    }
    if ( $req_path ) {
        $rest_prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/'; // 通常 /wp-json/
        if ( strpos( $req_path, $rest_prefix ) !== false ) {         // /wp-json/（サブディレクトリ含む）
            // REST APIパスでも、mute_tokenが無ければ従来通りスルー
            if ( ! isset( $_POST['mute_token'] ) ) return;
        }
        if ( strpos( $req_path, 'wp-comments-post.php' ) !== false ) return; // コメント投稿
        if ( strpos( $req_path, 'wp-login.php' ) !== false )         return; // ログイン
        if ( strpos( $req_path, 'xmlrpc.php' ) !== false )           return; // XML-RPC
        if ( strpos( $req_path, 'wp-cron.php' ) !== false )          return; // Cron
    }

    // WooCommerce有効時は一律除外（init時点ではis_checkout()/is_cart()が使えないため）
    if ( function_exists( 'WC' ) ) {
        // WooCommerce有効サイトでも、mute_tokenが無ければ従来通り一律除外
        if ( ! isset( $_POST['mute_token'] ) ) return;
    }

    // ── 肝：MUTEのトークン欄が無い送信はMUTE対象外。一切触らない ──
    //   client.jsは保護対象フォームにのみ mute_token(hidden) を差し込む（worker.js 1956–1961行）。
    //   欄が無い＝MUTE非関与のフォーム、またはトークン未発行（API障害等）のため、
    //   可用性優先（fail-open）でスルーする。これによりコメント・他フォーム・RESTを壊さない。
    //   ただし、スパムIPからの送信はトークンの有無にかかわらず止める（ログイン中のユーザーは対象外）。
    if ( ! isset( $_POST['mute_token'] ) ) {
        if ( ! is_user_logged_in() && mute_is_blocking_enabled() ) {
            $ip = mute_client_ip();
            if ( mute_is_spam_ip( $ip ) ) {
                mute_report_block( $ip, 'spam_ip' );
                status_header( 200 );
                exit;
            }
        }
        return;
    }

    // ── ここから先は「MUTE保護フォームからの送信」とみなしトークンを検証 ──
    $token = sanitize_text_field( wp_unslash( $_POST['mute_token'] ) );
    $ip    = mute_client_ip();

    // トークン検証（タイムアウト・KVエラー時は通す）
    $verified = mute_verify_token( $token, $ip );
    if ( 'ok' !== $verified ) {
        // Botとして処理：何もせず終了（エラー表示なし）
        // ただし遮断は mute_is_blocking_enabled() が true のときのみ。停止中サイトでは
        // ページキャッシュに残った失効トークンで人間の正規送信を消してしまうため、
        // 必ずゲートを通す（下のIP通報で収集は継続される）。
        if ( mute_is_blocking_enabled() ) {
            mute_report_block( $ip, 'spam_ip' === $verified ? 'spam_ip' : 'token_invalid' ); // IPの通知を兼ねる
            status_header( 200 ); // 403ではなく200を返してBotを混乱させる
            exit;
        }

        // WP-Cronでバックグラウンド実行（フォーム送信レスポンスに影響しない）
        if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
            // WP-Cron無効時はフォールバック（blocking:false・失敗しても無視）
            $domain = wp_parse_url( home_url(), PHP_URL_HOST );
            wp_remote_post( MUTE_API_BASE . '/report-spam-ip', array(
                'timeout'  => 1,
                'blocking' => false,
                'body'     => json_encode( array( 'ip' => $ip, 'domain' => $domain ) ),
                'headers'  => array( 'Content-Type' => 'application/json' ),
            ) );
        } elseif ( ! wp_next_scheduled( 'mute_report_spam_ip_event', array( $ip ) ) ) {
            wp_schedule_single_event( time(), 'mute_report_spam_ip_event', array( $ip ) );
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
}
