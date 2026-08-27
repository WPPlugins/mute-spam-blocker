<?php
/**
 * Plugin Name: MUTE – Contact Form Spam Blocker Without CAPTCHA
 * Plugin URI:  https://mute-it.com/en/
 * Description: Automatically blocks spam from contact forms. No CAPTCHA. No friction. Just one script.
 * Version:     1.0.16
 * Author:      Ryu-Raku Inc.
 * Author URI:  https://www.ryu-raku.co.jp/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mute-spam-blocker
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'MUTE_VERSION',    '1.0.16' );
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

// WP 4.6以降は自動ロードのためload_plugin_textdomainは不要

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
    $response = wp_remote_get( MUTE_STATUS_URL, array(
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
//   スパム遮断（exit）は trial / active のときだけ行う。トライアル終了（stopped /
//   expired）・解約・未登録のサイトでは一切遮断せず、フォーム送信を素通しさせる。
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
    set_transient( MUTE_STATUS_STR_TRANSIENT, $status,
        ( 'error' === $status ) ? MUTE_STATUS_ERROR_TTL : MUTE_STATUS_CACHE_TTL );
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
    $signup = mute_base_url() . 'signup/?from=wp&domain=' . rawurlencode( get_site_url() );
    ?>
    <tr class="plugin-update-tr active">
      <td colspan="4" class="plugin-update colspanchange">
        <div class="update-message notice inline notice-error notice-alt">
          <p>
            <strong><?php esc_html_e( 'Domain authentication is not complete — spam is not being blocked.', 'mute-spam-blocker' ); ?></strong><br>
            <?php esc_html_e( 'The plugin is active, but MUTE works on a per-domain basis. Until this domain is authenticated, sales emails and spam keep coming through exactly as before.', 'mute-spam-blocker' ); ?>
            <a href="<?php echo esc_url( $signup ); ?>" target="_blank" rel="noopener"><strong><?php esc_html_e( 'Register and authenticate this domain', 'mute-spam-blocker' ); ?></strong></a>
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
    wp_enqueue_style( 'mute-admin-css', plugin_dir_url( __FILE__ ) . 'assets/css/admin.css', array(), MUTE_VERSION );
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
    $data      = mute_get_status();
    $status    = isset( $data['status'] )         ? $data['status']               : 'error';
    $domain    = isset( $data['domain'] )         ? $data['domain']               : get_site_url();
    $days_left = isset( $data['days_left'] )      ? (int) $data['days_left']      : null;
    $blocked   = isset( $data['blocked_30days'] ) ? (int) $data['blocked_30days'] : 0;
    $wp_token  = isset( $data['token'] )          ? $data['token']                : '';
    $apply_url = $wp_token
        ? mute_base_url() . 'apply/?token=' . rawurlencode( $wp_token ) . '&from=wp'
        : MUTE_APPLY_URL;
    ?>
    <div class="mute-wrap">
        <div class="mute-header">
            <span class="mute-logo">MUTE</span>
            <span class="mute-tagline">Spam Blocker</span>
        </div>

        <?php if ( $status === 'unregistered' ) : ?>
        <div class="mute-card mute-card--warn" id="mute-unregistered-block">
            <p class="mute-notice-title"><?php esc_html_e( '⛔ Not registered — spam is not being blocked', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'MUTE works on a per-domain basis. Sign up for a free trial at mute-it.com and authenticate this domain.', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'Until authentication completes and the domain matches, no spam is blocked — even with the plugin active.', 'mute-spam-blocker' ); ?></p>
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( 'Domain to authenticate', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value"><?php echo esc_html( $domain ); ?></span>
            </div>
            <a href="<?php echo esc_url( mute_base_url() . 'signup/?from=wp&domain=' . rawurlencode( get_site_url() ) ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Register and authenticate your domain', 'mute-spam-blocker' ); ?></a>
            <div class="mute-multisite-note">
                <strong><?php esc_html_e( 'WordPress Multisite users:', 'mute-spam-blocker' ); ?></strong>
                <?php esc_html_e( 'If your sites use different domains, each domain requires a separate MUTE account.', 'mute-spam-blocker' ); ?>
            </div>
        </div>

        <?php elseif ( $status === 'trial' ) :
            $warn = ( $days_left !== null && $days_left <= 7 ); ?>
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
                <?php
                $dashboard_link = '<a href="' . esc_url( MUTE_DASHBOARD ) . '" target="_blank" rel="noopener">' . esc_html__( 'Dashboard', 'mute-spam-blocker' ) . '</a>';
                /* translators: %s: link to MUTE Dashboard */
                printf( '<p class="mute-dashboard-note">' . esc_html__( '※ View graphs on your %s.', 'mute-spam-blocker' ) . '</p>', wp_kses( $dashboard_link, array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ) );
                ?>
            </div>
            <div class="mute-card mute-card--trial <?php echo $warn ? 'mute-card--trial-warn' : ''; ?>">
                <p class="mute-trial-label"><?php echo $warn ? esc_html__( '⚠️ Free Trial Remaining', 'mute-spam-blocker' ) : esc_html__( 'Free Trial Remaining', 'mute-spam-blocker' ); ?></p>
                <p class="mute-trial-days"><?php echo esc_html( $days_left ); ?></p>
                <p class="mute-trial-unit"><?php esc_html_e( 'days', 'mute-spam-blocker' ); ?></p>
                <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade to Paid Plan', 'mute-spam-blocker' ); ?></a>
            </div>
        </div>
        <div class="mute-card mute-card--actions">
            <a href="<?php echo esc_url( MUTE_DASHBOARD ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--secondary"><?php esc_html_e( 'Open Dashboard', 'mute-spam-blocker' ); ?></a>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade to Paid Plan', 'mute-spam-blocker' ); ?></a>
        </div>

        <?php elseif ( $status === 'expired' ) : ?>
        <div class="mute-card mute-card--expired">
            <p class="mute-notice-title"><?php esc_html_e( '⚠️ Free Trial Expired', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'Spam blocking is currently paused. Please upgrade to a paid plan to continue protection.', 'mute-spam-blocker' ); ?></p>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade to Paid Plan', 'mute-spam-blocker' ); ?></a>
        </div>
        <div class="mute-card">
            <div class="mute-row">
                <span class="mute-label"><?php esc_html_e( 'Authenticated Domain', 'mute-spam-blocker' ); ?></span>
                <span class="mute-value"><?php echo esc_html( $domain ); ?></span>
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
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Upgrade to Paid Plan', 'mute-spam-blocker' ); ?></a>
        </div>

        <?php elseif ( $status === 'stopped' ) : ?>
        <div class="mute-card mute-card--expired">
            <p class="mute-notice-title"><?php esc_html_e( '⚠️ Free trial has ended', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'Spam blocking is currently stopped. To continue protection, please subscribe. Your registered email and domain will be carried over automatically.', 'mute-spam-blocker' ); ?></p>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Subscribe Now', 'mute-spam-blocker' ); ?></a>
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
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Subscribe Now', 'mute-spam-blocker' ); ?></a>
        </div>

        <?php elseif ( $status === 'cancelled' ) : ?>
        <div class="mute-card mute-card--expired">
            <p class="mute-notice-title"><?php esc_html_e( '⚠️ Subscription has ended', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'Your MUTE subscription has been cancelled and spam blocking is currently stopped. To resume protection, please subscribe again. Your registered email and domain will be carried over automatically.', 'mute-spam-blocker' ); ?></p>
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Subscribe Again', 'mute-spam-blocker' ); ?></a>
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
            <a href="<?php echo esc_url( $apply_url ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Subscribe Again', 'mute-spam-blocker' ); ?></a>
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
    // 将来wp_optionsに保存するデータがあればここで削除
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

function mute_verify_token( $token ) {
    if ( empty( $token ) ) return false;
    $response = wp_remote_get( MUTE_VERIFY_URL . '?token=' . rawurlencode( $token ), array(
        'timeout' => 3,
    ) );
    // タイムアウト・エラー時は可用性優先で通す
    if ( is_wp_error( $response ) ) return true;
    if ( wp_remote_retrieve_response_code( $response ) !== 200 ) return true;
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    return isset( $body['ok'] ) && $body['ok'] === true;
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
    if ( is_admin() ) return;                                    // 管理画面
    if ( wp_doing_ajax() ) return;                               // admin-ajax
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
        // IP情報のみMUTE本体に通知し、spam_ip KVに蓄積させる（blocking=false で遅延なし）。
        $ip = sanitize_text_field( wp_unslash(
            $_SERVER['HTTP_CF_CONNECTING_IP']
            ?? $_SERVER['HTTP_X_FORWARDED_FOR']
            ?? $_SERVER['REMOTE_ADDR']
            ?? ''
        ) );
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
        // 【重要】遮断は契約中（trial / active）のサイトでのみ行う。
        //   トライアル終了後・解約後・未登録のサイトでは exit せず素通しさせる。
        //   スコア判定と上のIP通報はステータスに関わらず実行するため、
        //   無課金サイトからのスパムIP収集は従来どおり継続する。
        //   mute_is_blocking_enabled() をこの位置（スコア3点以上＝Bot確定後）で
        //   呼ぶことで、正規ユーザーの送信にAPI往復のレイテンシを乗せない。
        if ( $header_score >= 3 && mute_is_blocking_enabled() ) {
            status_header( 200 );
            exit;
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
    if ( ! isset( $_POST['mute_token'] ) ) return;

    // ── ここから先は「MUTE保護フォームからの送信」とみなしトークンを検証 ──
    $token = sanitize_text_field( wp_unslash( $_POST['mute_token'] ) );

    // トークン検証（タイムアウト・KVエラー時は通す）
    if ( ! mute_verify_token( $token ) ) {
        $ip = sanitize_text_field( wp_unslash(
            $_SERVER['HTTP_CF_CONNECTING_IP']
            ?? $_SERVER['HTTP_X_FORWARDED_FOR']
            ?? $_SERVER['REMOTE_ADDR']
            ?? ''
        ) );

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

        // Botとして処理：何もせず終了（エラー表示なし）
        // ただし遮断は契約中（trial / active）のサイトのみ。停止中サイトでは
        // ページキャッシュに残った失効トークンで人間の正規送信を消してしまうため、
        // 必ずゲートを通す（IP通報は上で済ませてあるので収集は継続される）。
        if ( mute_is_blocking_enabled() ) {
            status_header( 200 ); // 403ではなく200を返してBotを混乱させる
            exit;
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
}
