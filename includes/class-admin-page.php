<?php
/**
 * The Tools → SandyWP Cloner admin screen: settings form + live status, enqueued assets.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Admin_Page {

	const SLUG = 'sandywp-cloner';

	/**
	 * @var Settings
	 */
	private $settings;

	/**
	 * @param Settings $settings Connection settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register menu + asset hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the Tools submenu.
	 */
	public function add_menu() {
		add_management_page(
			__( 'SandyWP Cloner', 'sandywp-cloner' ),
			__( 'SandyWP Cloner', 'sandywp-cloner' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Enqueue the page assets and the localized config.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}

		// Brand fonts, loaded only on this admin page. Graceful system fallbacks are declared in
		// admin.css, so a blocked/offline Google Fonts request never breaks the layout.
		wp_enqueue_style(
			'sandywp-cloner-fonts',
			'https://fonts.googleapis.com/css2?family=DM+Sans:opsz,wght@9..40,400;9..40,500;9..40,600&family=Hind+Vadodara:wght@600;700&display=swap',
			array(),
			SANDYWP_CLONER_VERSION
		);
		wp_enqueue_style(
			'sandywp-cloner',
			SANDYWP_CLONER_URL . 'assets/css/admin.css',
			array( 'sandywp-cloner-fonts' ),
			SANDYWP_CLONER_VERSION
		);
		wp_enqueue_script(
			'sandywp-cloner',
			SANDYWP_CLONER_URL . 'assets/js/admin.js',
			array(),
			SANDYWP_CLONER_VERSION,
			true
		);

		$settings = $this->settings;
		wp_localize_script(
			'sandywp-cloner',
			'SandyWPCloner',
			array(
				'ajax'         => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( Ajax_Controller::NONCE ),
				'initial'      => ( new Status_Store() )->get(),
				'cronDisabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'connected'    => $settings->is_connected(),
				'accountEmail' => $settings->account_email(),
				'siteHost'     => wp_parse_url( home_url(), PHP_URL_HOST ),
				'history'      => $this->history_for_js(),
				'i18n'         => array(
					'required'         => __( 'Paste your API token first.', 'sandywp-cloner' ),
					'failed'           => __( 'Could not start the clone.', 'sandywp-cloner' ),
					'open'             => __( 'Open sandbox logged in', 'sandywp-cloner' ),
					'visit'            => __( 'Visit site', 'sandywp-cloner' ),
					'starting'         => __( 'Starting…', 'sandywp-cloner' ),
					'cancelConfirm'    => __( 'Cancel this clone?', 'sandywp-cloner' ),
					'canceling'        => __( 'Canceling…', 'sandywp-cloner' ),
					'dismiss'          => __( 'Dismiss', 'sandywp-cloner' ),
					'saving'           => __( 'Saving…', 'sandywp-cloner' ),
					'saved'            => __( 'Saved', 'sandywp-cloner' ),
					'saveFailed'       => __( 'Could not save the token.', 'sandywp-cloner' ),
					'diagRunning'      => __( 'Running…', 'sandywp-cloner' ),
					'diagRun'          => __( 'Run diagnostics', 'sandywp-cloner' ),
					'diagFailed'       => __( 'Diagnostics request failed.', 'sandywp-cloner' ),
					'forceRunning'     => __( 'Starting…', 'sandywp-cloner' ),
					'forceRun'         => __( 'Force run', 'sandywp-cloner' ),
					'forceRunFailed'   => __( 'Could not force-run the clone.', 'sandywp-cloner' ),
					'forceRunStarted'  => __( 'Force run started packaging your site…', 'sandywp-cloner' ),
					'stuckHint'        => __( 'Still queued? Try the Diagnostics section below.', 'sandywp-cloner' ),
					'logEmpty'         => __( 'No log entries yet.', 'sandywp-cloner' ),
					'connecting'       => __( 'Connecting…', 'sandywp-cloner' ),
					'connectFailed'    => __( 'Could not start the connection. Try again.', 'sandywp-cloner' ),
					'disconnectConfirm' => __( 'Disconnect this site from SandyWP?', 'sandywp-cloner' ),
					'disconnecting'    => __( 'Disconnecting…', 'sandywp-cloner' ),
					'disconnectFailed' => __( 'Could not disconnect.', 'sandywp-cloner' ),
					'copy'             => __( 'Copy', 'sandywp-cloner' ),
					'copied'           => __( 'Copied', 'sandywp-cloner' ),
					'validating'       => __( 'Checking…', 'sandywp-cloner' ),
					/* translators: %s: account email. */
					'validOk'          => __( 'Valid connected as %s', 'sandywp-cloner' ),
					'validFail'        => __( 'That token was not accepted.', 'sandywp-cloner' ),
					'cloneBtn'         => __( 'Clone to SandyWP', 'sandywp-cloner' ),
					/* translators: 1: size, 2: time estimate. */
					'cloneBtnFull'     => __( 'Clone to SandyWP %1$s, ~%2$s', 'sandywp-cloner' ),
					'retryNoMedia'     => __( 'Retry without media', 'sandywp-cloner' ),
					'expired'          => __( 'Expired', 'sandywp-cloner' ),
					'preflightFailed'  => __( 'Could not size this site.', 'sandywp-cloner' ),
					'skeleton'         => __( 'Sizing…', 'sandywp-cloner' ),
				),
			)
		);
	}

	/**
	 * Recent clones for the JS, formatted for display (date label + host + size string).
	 *
	 * @return array<int,array{url:string,host:string,date:string,size:string}>
	 */
	private function history_for_js() {
		$out = array();
		foreach ( History::all() as $entry ) {
			if ( empty( $entry['url'] ) ) {
				continue;
			}
			$out[] = array(
				'url'  => $entry['url'],
				'host' => (string) wp_parse_url( $entry['url'], PHP_URL_HOST ),
				'date' => date_i18n( 'M j', isset( $entry['date'] ) ? (int) $entry['date'] : time() ),
				'size' => ! empty( $entry['bytes'] ) ? size_format( (int) $entry['bytes'] ) : '',
			);
		}
		return $out;
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'sandywp-cloner' ) );
		}
		$base_url    = $this->settings->base_url();
		$token       = $this->settings->token();
		$connected   = $this->settings->is_connected();
		$email       = $this->settings->account_email();
		$cron_off    = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$account_url = $base_url . '/account';
		// The whole screen is one of two macro-states: connected (clone hero) or first-run (connect
		// hero). JS refines this per clone status; the server sets the initial class so there's no flash.
		$root_class = 'swp' . ( $connected ? ' is-connected' : ' is-firstrun' );
		?>
		<div class="<?php echo esc_attr( $root_class ); ?>" id="swp-root">
			<input type="hidden" id="swp-base" value="<?php echo esc_attr( $base_url ); ?>" />

			<?php $this->connect_notice(); ?>

			<?php // ── Connection strip (connected state) ───────────────────────────── ?>
			<div class="swp-conn-strip" id="swp-conn-strip"<?php echo $connected ? '' : ' hidden'; ?>>
				<span class="swp-pill swp-pill-ready"><?php esc_html_e( 'Connected', 'sandywp-cloner' ); ?></span>
				<span class="swp-conn-who">
					<?php if ( '' !== $email ) : ?>
						<?php
						/* translators: %s: account email. */
						printf( esc_html__( 'as %s', 'sandywp-cloner' ), '<b id="swp-conn-email">' . esc_html( $email ) . '</b>' );
						?>
					<?php else : ?>
						<b id="swp-conn-email"><?php esc_html_e( 'your SandyWP account', 'sandywp-cloner' ); ?></b>
					<?php endif; ?>
				</span>
				<span class="swp-conn-spacer"></span>
				<button type="button" class="swp-linkbtn" id="swp-disconnect"><?php esc_html_e( 'Disconnect', 'sandywp-cloner' ); ?></button>
			</div>

			<?php // ── Clone hero (connected + idle) ─────────────────────────────────── ?>
			<section class="swp-window swp-tape" id="swp-clone-card"<?php echo $connected ? '' : ' hidden'; ?>>
				<div class="swp-window-head">
					<div>
						<p class="swp-kicker"><?php esc_html_e( 'SandyWP / clone', 'sandywp-cloner' ); ?></p>
						<h2 class="swp-window-title"><?php esc_html_e( 'Clone this site', 'sandywp-cloner' ); ?></h2>
					</div>
					<div class="swp-dots" aria-hidden="true"><span></span><span></span><span></span></div>
				</div>
				<p class="swp-window-sub"><?php esc_html_e( 'A fresh, disposable sandbox with your database, themes, plugins and media.', 'sandywp-cloner' ); ?></p>

				<?php // Pre-flight manifest filled async by JS; skeleton until then. ?>
				<div class="swp-manifest" id="swp-manifest" aria-live="polite">
					<div><span class="swp-k"><?php esc_html_e( 'Database', 'sandywp-cloner' ); ?></span><div class="swp-v" id="swp-m-db"><span class="swp-skel"></span></div></div>
					<div><span class="swp-k"><?php esc_html_e( 'Files & media', 'sandywp-cloner' ); ?></span><div class="swp-v" id="swp-m-files"><span class="swp-skel"></span></div></div>
					<div><span class="swp-k"><?php esc_html_e( 'Est. time', 'sandywp-cloner' ); ?></span><div class="swp-v" id="swp-m-time"><span class="swp-skel"></span></div></div>
				</div>
				<p class="swp-fineprint swp-manifest-note"><?php esc_html_e( 'Sizes are measured before compression the actual upload is usually smaller.', 'sandywp-cloner' ); ?></p>

				<?php // Trim the clone five exclusions with live MB deltas. ?>
				<details class="swp-trim" id="swp-trim">
					<summary>
						<span class="swp-chev" aria-hidden="true">&#9654;</span>
						<?php esc_html_e( 'Trim the clone', 'sandywp-cloner' ); ?>
						<span class="swp-save-hint" id="swp-trim-hint"></span>
					</summary>
					<div class="swp-trim-body">
						<label class="swp-trim-row">
							<input type="checkbox" id="swp-x-media" data-delta="exclude_media" />
							<span class="swp-lbl"><?php esc_html_e( 'Skip media library', 'sandywp-cloner' ); ?><small><?php esc_html_e( 'Your uploads folder the biggest speed-up', 'sandywp-cloner' ); ?></small></span>
							<span class="swp-delta" id="swp-d-media"></span>
						</label>
						<label class="swp-trim-row">
							<input type="checkbox" id="swp-x-revisions" data-delta="exclude_revisions" />
							<span class="swp-lbl"><?php esc_html_e( 'Skip post revisions', 'sandywp-cloner' ); ?></span>
							<span class="swp-delta" id="swp-d-revisions"></span>
						</label>
						<label class="swp-trim-row">
							<input type="checkbox" id="swp-x-spam" data-delta="exclude_spam_comments" />
							<span class="swp-lbl"><?php esc_html_e( 'Skip spam & trashed comments', 'sandywp-cloner' ); ?></span>
							<span class="swp-delta" id="swp-d-spam"></span>
						</label>
						<label class="swp-trim-row">
							<input type="checkbox" id="swp-x-themes" data-delta="exclude_inactive_themes" />
							<span class="swp-lbl"><?php esc_html_e( 'Skip inactive themes', 'sandywp-cloner' ); ?></span>
							<span class="swp-delta" id="swp-d-themes"></span>
						</label>
						<label class="swp-trim-row">
							<input type="checkbox" id="swp-x-plugins" data-delta="exclude_inactive_plugins" />
							<span class="swp-lbl"><?php esc_html_e( 'Skip inactive plugins', 'sandywp-cloner' ); ?></span>
							<span class="swp-delta" id="swp-d-plugins"></span>
						</label>
					</div>
				</details>

				<?php if ( $cron_off ) : ?>
				<div class="swp-cron-notice"><?php esc_html_e( 'WP-Cron is disabled on this site. If the clone gets stuck on “Queued”, use Clone (Alternative).', 'sandywp-cloner' ); ?></div>
				<?php endif; ?>

				<button class="swp-btn swp-btn-big" id="swp-start"><?php esc_html_e( 'Clone to SandyWP', 'sandywp-cloner' ); ?></button>
				<p class="swp-fineprint"><?php esc_html_e( 'Runs in the background. You can close this tab any time.', 'sandywp-cloner' ); ?></p>
			</section>

			<?php // ── In progress (staged checklist) ───────────────────────────────── ?>
			<section class="swp-window swp-tape" id="swp-progress-card" hidden>
				<div class="swp-window-head">
					<div>
						<p class="swp-kicker"><?php esc_html_e( 'SandyWP / clone in progress', 'sandywp-cloner' ); ?></p>
						<h2 class="swp-window-title"><?php esc_html_e( 'Building your sandbox', 'sandywp-cloner' ); ?></h2>
					</div>
					<span class="swp-pill swp-pill-working" id="swp-progress-pill"><?php esc_html_e( 'Working', 'sandywp-cloner' ); ?></span>
				</div>

				<div class="swp-stages" id="swp-stages">
					<div class="swp-stage" id="swp-stage-package">
						<div class="swp-mark" aria-hidden="true"></div>
						<div class="swp-stage-body">
							<div class="swp-stage-t"><?php esc_html_e( 'Package', 'sandywp-cloner' ); ?></div>
							<div class="swp-stage-d"><?php esc_html_e( 'Database + files archived', 'sandywp-cloner' ); ?></div>
						</div>
					</div>
					<div class="swp-stage" id="swp-stage-upload">
						<div class="swp-mark" aria-hidden="true"></div>
						<div class="swp-stage-body">
							<div class="swp-stage-t"><?php esc_html_e( 'Upload', 'sandywp-cloner' ); ?></div>
							<div class="swp-stage-d"><span class="swp-mono" id="swp-upload-line"></span></div>
							<div class="swp-bar" id="swp-upload-bar"><div class="swp-bar-fill" id="swp-barfill"></div></div>
						</div>
					</div>
					<div class="swp-stage" id="swp-stage-restore">
						<div class="swp-mark" aria-hidden="true"></div>
						<div class="swp-stage-body">
							<div class="swp-stage-t"><?php esc_html_e( 'Restore on SandyWP', 'sandywp-cloner' ); ?></div>
							<div class="swp-stage-d" id="swp-restore-line"><?php esc_html_e( 'Usually under a minute', 'sandywp-cloner' ); ?></div>
							<div class="swp-bar" id="swp-restore-bar" hidden><div class="swp-bar-fill" id="swp-restore-barfill"></div></div>
							<div class="swp-mono swp-restore-heartbeat" id="swp-restore-heartbeat" hidden></div>
						</div>
					</div>
				</div>

				<div class="swp-alt-clone" id="swp-alt-clone" hidden>
					<p class="swp-alt-clone-hint"><?php esc_html_e( 'Looks like the clone is stuck WP-Cron may not be firing on this server. Run it directly instead.', 'sandywp-cloner' ); ?></p>
					<button type="button" class="swp-btn swp-btn-outline swp-inline" id="swp-clone-alt"><?php esc_html_e( 'Clone (Alternative)', 'sandywp-cloner' ); ?></button>
				</div>

				<div class="swp-progress-foot">
					<p class="swp-note"><?php esc_html_e( 'Safe to close this tab the clone keeps running and this page picks it back up.', 'sandywp-cloner' ); ?></p>
					<button type="button" class="swp-btn swp-btn-danger-quiet swp-inline" id="swp-cancel"><?php esc_html_e( 'Cancel clone', 'sandywp-cloner' ); ?></button>
				</div>
			</section>

			<?php // ── Success ───────────────────────────────────────────────────────── ?>
			<section class="swp-window swp-tape" id="swp-success-card" hidden>
				<div class="swp-success">
					<div class="swp-badge" aria-hidden="true">&#10003;</div>
					<h3><?php esc_html_e( 'Your sandbox is live', 'sandywp-cloner' ); ?></h3>
					<p class="swp-success-sub" id="swp-success-sub"></p>
					<div class="swp-url-chip">
						<span class="swp-url" id="swp-success-url"></span>
						<button type="button" id="swp-copy"><?php esc_html_e( 'Copy', 'sandywp-cloner' ); ?></button>
					</div>
					<div class="swp-success-actions">
						<a class="swp-btn" id="swp-open" target="_blank" rel="noopener"><?php esc_html_e( 'Open sandbox logged in', 'sandywp-cloner' ); ?></a>
						<a class="swp-linkbtn" id="swp-visit" target="_blank" rel="noopener"><?php esc_html_e( 'Visit site', 'sandywp-cloner' ); ?> &#8599;</a>
					</div>
					<p class="swp-expiry-note"><?php esc_html_e( 'The one-click login link works once.', 'sandywp-cloner' ); ?></p>
					<div class="swp-success-dismiss">
						<button type="button" class="swp-linkbtn" id="swp-dismiss"><?php esc_html_e( 'Clone again', 'sandywp-cloner' ); ?></button>
					</div>
				</div>
			</section>

			<?php // ── Failure ───────────────────────────────────────────────────────── ?>
			<section class="swp-window" id="swp-error-card" hidden>
				<div class="swp-err-head">
					<div class="swp-err-icon" aria-hidden="true">!</div>
					<div>
						<h3><?php esc_html_e( 'Clone didn’t finish', 'sandywp-cloner' ); ?></h3>
						<p id="swp-err-message"></p>
					</div>
				</div>
				<div class="swp-err-hint" id="swp-err-hint" hidden>
					<span class="swp-k"><?php esc_html_e( 'What to try', 'sandywp-cloner' ); ?></span>
					<span id="swp-err-hint-text"></span>
				</div>
				<div class="swp-err-actions">
					<button type="button" class="swp-btn" id="swp-err-retry" hidden></button>
					<a class="swp-btn" id="swp-err-reconnect" hidden><?php esc_html_e( 'Reconnect', 'sandywp-cloner' ); ?></a>
					<button type="button" class="swp-btn swp-btn-outline" id="swp-err-dismiss"><?php esc_html_e( 'Dismiss', 'sandywp-cloner' ); ?></button>
				</div>
			</section>

			<?php // ── First run · connect hero ───────────────────────────────────────── ?>
			<section class="swp-window swp-tape" id="swp-connect-card"<?php echo $connected ? ' hidden' : ''; ?>>
				<div class="swp-window-head">
					<div>
						<p class="swp-kicker"><?php esc_html_e( 'SandyWP / connect', 'sandywp-cloner' ); ?></p>
						<h2 class="swp-window-title"><?php esc_html_e( 'Connect to SandyWP', 'sandywp-cloner' ); ?></h2>
					</div>
					<div class="swp-dots" aria-hidden="true"><span></span><span></span><span></span></div>
				</div>
				<p class="swp-window-sub"><?php esc_html_e( 'Link this site to your SandyWP account in one click then clone it into a disposable sandbox any time.', 'sandywp-cloner' ); ?></p>

				<button type="button" class="swp-btn swp-btn-big" id="swp-connect"><?php esc_html_e( 'Connect to SandyWP', 'sandywp-cloner' ); ?></button>
				<p class="swp-connect-alt">
					<button type="button" class="swp-linkbtn" id="swp-token-toggle"><?php esc_html_e( 'Connect with an API token instead', 'sandywp-cloner' ); ?></button>
				</p>

				<?php // Demoted manual-token fallback, revealed by the link above. ?>
				<div class="swp-token-fallback" id="swp-token-fallback" hidden>
					<ol class="swp-steps">
						<li>
							<?php
							printf(
								/* translators: %s: link to the SandyWP account page. */
								esc_html__( 'Open your %s', 'sandywp-cloner' ),
								'<a href="' . esc_url( $account_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'SandyWP account page ↗', 'sandywp-cloner' ) . '</a>'
							);
							?>
						</li>
						<li><?php esc_html_e( 'Create an API token and copy it', 'sandywp-cloner' ); ?></li>
						<li><?php esc_html_e( 'Paste it below it’s checked instantly', 'sandywp-cloner' ); ?></li>
					</ol>
					<label class="swp-field">
						<span><?php esc_html_e( 'API token', 'sandywp-cloner' ); ?></span>
						<input type="password" id="swp-token" value="<?php echo esc_attr( $token ); ?>" autocomplete="off" placeholder="swp_…" />
						<span class="swp-valid" id="swp-token-valid" hidden></span>
					</label>
					<button type="button" class="swp-btn swp-btn-big" id="swp-save"><?php esc_html_e( 'Save & continue', 'sandywp-cloner' ); ?></button>
				</div>
			</section>

			<?php // ── Recent clones ──────────────────────────────────────────────────── ?>
			<div class="swp-history" id="swp-history" hidden>
				<h3><?php esc_html_e( 'Recent clones', 'sandywp-cloner' ); ?></h3>
				<div class="swp-history-list" id="swp-history-list"></div>
			</div>

			<?php // ── Diagnostics (kept functionally identical, restyled) ────────────── ?>
			<details class="swp-window swp-diag" id="swp-diag">
				<summary><?php esc_html_e( 'Diagnostics', 'sandywp-cloner' ); ?></summary>
				<p class="swp-diag-hint"><?php esc_html_e( 'If your clone is stuck on “Queued”, click below to find out why. The loopback test makes one HTTP request to wp-cron.php it will take a few seconds.', 'sandywp-cloner' ); ?></p>
				<button type="button" class="swp-btn swp-btn-outline swp-inline" id="swp-diag-run"><?php esc_html_e( 'Run diagnostics', 'sandywp-cloner' ); ?></button>
				<div id="swp-diag-results" hidden></div>
				<div class="swp-diag-force" id="swp-diag-force" hidden>
					<p class="swp-diag-hint"><?php esc_html_e( 'WP-Cron cannot fire the clone automatically on this server. Click “Force run” to run it right now the clone keeps going in the background even after you navigate away.', 'sandywp-cloner' ); ?></p>
					<button type="button" class="swp-btn swp-btn-outline swp-inline" id="swp-force-run"><?php esc_html_e( 'Force run', 'sandywp-cloner' ); ?></button>
				</div>
				<div class="swp-diag-log" id="swp-diag-log" hidden>
					<p class="swp-diag-log-title"><?php esc_html_e( 'Activity log', 'sandywp-cloner' ); ?></p>
					<pre id="swp-diag-log-pre"></pre>
				</div>
			</details>
		</div>
		<?php
	}

	/**
	 * Render a dismissible notice for the outcome of an OAuth connect that bounced back to this
	 * page. Connect::finish() appends `sandywp_connect_done` (=connected|denied|state|error) and,
	 * for the error case, an optional `sandywp_connect_msg`. Success is silent the page already
	 * shows the connected state. Everything output is escaped; the machine status is mapped to
	 * translated copy rather than echoing raw server text.
	 */
	private function connect_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag on a top-level redirect (the OAuth state was already verified in Connect); renders no privileged action.
		$status = isset( $_GET['sandywp_connect_done'] ) ? sanitize_key( wp_unslash( $_GET['sandywp_connect_done'] ) ) : '';
		if ( '' === $status || 'connected' === $status ) {
			return; // Nothing to say on success or a normal page load.
		}

		// Map the machine status to translated, user-facing copy (never echo the raw status).
		$messages = array(
			'denied' => __( 'Connection cancelled. You didn’t approve access, so nothing was linked. You can try connecting again whenever you’re ready.', 'sandywp-cloner' ),
			'state'  => __( 'That connection link didn’t match this site it may have expired or been opened in a different browser. Start the connection again from the button below.', 'sandywp-cloner' ),
			'error'  => __( 'Couldn’t finish connecting to SandyWP. Please try again.', 'sandywp-cloner' ),
		);
		$message = isset( $messages[ $status ] ) ? $messages[ $status ] : $messages['error'];

		// 'denied' is a benign user choice → neutral (info) styling; state/error are problems → error.
		$is_error = 'denied' !== $status;

		// The error branch may carry a server detail (e.g. the exchange failure). Show it as a
		// secondary line, escaped it originates from our own translated API-client/token errors.
		$detail = '';
		if ( 'error' === $status ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
			$detail = isset( $_GET['sandywp_connect_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['sandywp_connect_msg'] ) ) : '';
		}
		?>
		<div class="swp-notice <?php echo $is_error ? 'swp-notice-error' : 'swp-notice-info'; ?>" id="swp-notice" role="alert">
			<div class="swp-notice-body">
				<p><?php echo esc_html( $message ); ?></p>
				<?php if ( '' !== $detail ) : ?>
					<p class="swp-notice-detail"><?php echo esc_html( $detail ); ?></p>
				<?php endif; ?>
			</div>
			<button type="button" class="swp-notice-x" id="swp-notice-dismiss" aria-label="<?php esc_attr_e( 'Dismiss', 'sandywp-cloner' ); ?>">&times;</button>
		</div>
		<?php
	}
}
