<?php
/**
 * Plugin Name: MUTE – Contact Form Spam Blocker
 * Plugin URI:  https://mute-it.com/en/
 * Description: Automatically blocks spam from contact forms. No CAPTCHA. No friction. Just one script.
 * Version:     1.0.13
 * Author:      Ryu-Raku Inc.
 * Author URI:  https://www.ryu-raku.co.jp/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mute-spam-blocker
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'MUTE_VERSION',    '1.0.13' );
define( 'MUTE_API_BASE',   'https://api.mute-it.com' );
define( 'MUTE_VERIFY_URL', MUTE_API_BASE . '/verify' );
define( 'MUTE_SCRIPT_URL', MUTE_API_BASE . '/client.js' );
define( 'MUTE_STATUS_URL', MUTE_API_BASE . '/wp/status' );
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

function mute_get_status() {
    $response = wp_remote_get( MUTE_STATUS_URL, array(
        'timeout' => 10,
        'headers' => array( 'Origin' => get_site_url() ),
    ) );
    if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
        return array( 'status' => 'error' );
    }
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( empty( $body ) || ! isset( $body['status'] ) ) { return array( 'status' => 'error' ); }
    return $body;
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
            <p class="mute-notice-title"><?php esc_html_e( '⚠️ Not registered yet', 'mute-spam-blocker' ); ?></p>
            <p class="mute-notice-text"><?php esc_html_e( 'To use MUTE, please sign up for a free trial at mute-it.com. After signing up, this page will automatically activate — no reload needed.', 'mute-spam-blocker' ); ?></p>
            <a href="<?php echo esc_url( mute_base_url() . 'signup/?from=wp&domain=' . rawurlencode( get_site_url() ) ); ?>" target="_blank" rel="noopener" class="mute-btn mute-btn--primary"><?php esc_html_e( 'Start Free Trial', 'mute-spam-blocker' ); ?></a>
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
                    <span class="mute-label"><?php esc_html_e( 'Registered Domain', 'mute-spam-blocker' ); ?></span>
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
                <span class="mute-label"><?php esc_html_e( 'Registered Domain', 'mute-spam-blocker' ); ?></span>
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
                <span class="mute-label"><?php esc_html_e( 'Registered Domain', 'mute-spam-blocker' ); ?></span>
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
                <span class="mute-label"><?php esc_html_e( 'Registered Domain', 'mute-spam-blocker' ); ?></span>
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
                    <span class="mute-label"><?php esc_html_e( 'Registered Domain', 'mute-spam-blocker' ); ?></span>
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

        if ( empty( $referer ) || ( $home_host !== '' && strpos( $referer, $home_host ) === false ) ) {
            $header_score++;
        }
        if ( empty( $accept_lang ) )                                  $header_score++;
        if ( stripos( $content_type, 'application/json' ) !== false ) $header_score += 2;

        // UAブラックリスト判定（worker.js の UA_BLACKLIST_PATTERNS と必ず同期すること）
        $ua_blacklist = array(
            '/auto-former/i',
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
        );
        foreach ( $ua_blacklist as $pattern ) {
            if ( preg_match( $pattern, $user_agent ) ) {
                $header_score += 2;
                break;
            }
        }

        // スコア3点以上＝明白なBot → 1通目から遮断（403ではなく200でBotを混乱させる）。
        // 3点未満は exit せず、上のIP通報のみ行って CF7 の通常処理に進む（fail-open維持）。
        if ( $header_score >= 3 ) {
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
        status_header( 200 ); // 403ではなく200を返してBotを混乱させる
        exit;
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
}
