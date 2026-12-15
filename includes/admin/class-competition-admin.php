<?php
/**
 * Strike And Win config as a WooCommerce Product Data tab, shown for lottery
 * (competition) products below the Spin To Win tab. Strike And Win is its own
 * competition type — the tab is NOT gated on Spin-to-Win.
 *
 * Ticket stock and end/draw date come from the Lottery product fields (not here).
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Competition_Admin
 */
class Nera_SAW_Competition_Admin {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'panel' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save' ), 20, 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'scripts' ) );
	}

	/**
	 * Tab for lottery products, below Spin To Win (85 -> 86).
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public static function add_tab( $tabs ) {
		$tabs['nera_strikeawin'] = array(
			'label'    => __( 'Strike And Win', 'nera-strikeawin' ),
			'target'   => 'nera_strikeawin_data',
			'class'    => array( 'show_if_lottery' ),
			'priority' => 86,
		);
		return $tabs;
	}

	/**
	 * Quiz-type conditional field JS (Type 1 per-question timer; Type 2 hidden).
	 *
	 * @param string $hook Hook.
	 */
	public static function scripts( $hook ) {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}
		wp_enqueue_style( 'nera-saw-admin', NERA_SAW_PLUGIN_URL . 'assets/css/admin.css', array(), NERA_SAW_VERSION );
		wp_register_script( 'nera-saw-admin-product', '', array( 'jquery' ), NERA_SAW_VERSION, true );
		wp_enqueue_script( 'nera-saw-admin-product' );
		$js = "(function($){
			function sync(){
				var t = $('#saw_quiz_type').val();
				var isWhole = t === 'whole_period';
				$('.saw-field-per-question').toggle(!isWhole);
				var \$whole = $('.saw-field-whole-period');
				\$whole.toggle(isWhole);
				// Hidden invalid controls (e.g. min=1, value=0) block WooCommerce product save.
				\$whole.find(':input').prop('disabled', !isWhole);
			}
			function syncFree(){
				$('.saw-field-live-draw').toggle($('#saw_is_free').is(':checked'));
			}
			$(document).on('change', '#saw_is_free', syncFree);
			$(function(){ syncFree(); });
			$(document).on('change', '#saw_quiz_type', sync);
			$(function(){ sync(); });

			$(document).on('click', '.saw-shortcode-box', function(){
				var text = $(this).find('code').text();
				if (navigator.clipboard) { navigator.clipboard.writeText(text); }
			});

			// Offline draw: add/remove prize rows. Clones the real parsed <tr>
			// node out of the <template>'s own content fragment (not a string
			// reparse — a bare <tr> HTML string gets silently dropped by some
			// parsers outside a <table>), then swaps the '__i__' placeholder
			// in each field's name for a freshly generated id so a new row
			// never collides with another row's array key on submit.
			$(document).on('click', '.saw-draw-prizes__add', function(){
				var tpl  = document.getElementById('saw-draw-prize-row-template');
				var row  = tpl.content.querySelector('tr').cloneNode(true);
				var freshId = 'saw_prize_new_' + Date.now() + '_' + Math.floor(Math.random() * 10000);
				row.querySelectorAll('[name]').forEach(function(el){
					el.setAttribute('name', el.getAttribute('name').replace('__i__', freshId));
				});
				document.querySelector('.saw-draw-prizes tbody').appendChild(row);
			});
			$(document).on('click', '.saw-draw-prizes__remove', function(){
				$(this).closest('tr').remove();
			});
		})(jQuery);";
		wp_add_inline_script( 'nera-saw-admin-product', $js );
	}

	/**
	 * One inline warning per level and language where a player of this
	 * competition has fewer unseen questions than one run draws there.
	 * `inline` keeps WordPress from moving the notice out of the tab.
	 *
	 * @param int $competition_id Product ID.
	 */
	public static function bank_depth_notices( $competition_id ) {
		foreach ( Nera_SAW_Question_Bank::bank_depth( $competition_id ) as $row ) {
			if ( $row['players_thin'] < 1 ) {
				continue;
			}
			$level = '' === $row['lang'] ? $row['label'] : $row['label'] . ' (' . strtoupper( $row['lang'] ) . ')';
			$text  = sprintf(
				/* translators: 1: level label and language, 2: number of players, 3: questions one run draws at the level, 4: questions in the bank at the level. */
				_n(
					'%1$s: %2$d player has fewer than %3$d unseen questions left (%4$d in the bank).',
					'%1$s: %2$d players have fewer than %3$d unseen questions left (%4$d in the bank).',
					$row['players_thin'],
					'nera-strikeawin'
				),
				$level,
				$row['players_thin'],
				$row['per_run'],
				$row['available']
			);
			echo '<div class="notice notice-warning inline saw-bank-depth"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Panel markup.
	 */
	public static function panel() {
		global $post;
		$product_id = (int) $post->ID;
		$config     = Nera_SAW_Competition_Config::get( $product_id );
		$is_comp    = Nera_SAW_Competition_Config::is_competition( $product_id );
		?>
		<div id="nera_strikeawin_data" class="panel woocommerce_options_panel hidden">
			<?php
			if ( $is_comp && $product_id > 0 && 'auto-draft' !== get_post_status( $product_id ) ) {
				self::bank_depth_notices( $product_id );
			}
			?>
			<div class="options_group">
				<p class="form-field">
					<label for="saw_quiz_enabled"><?php esc_html_e( 'Earn tickets via the Strike And Win quiz', 'nera-strikeawin' ); ?></label>
					<input type="checkbox" class="checkbox" name="saw_quiz_enabled" id="saw_quiz_enabled" value="1" <?php checked( $is_comp, true ); ?> />
					<span class="description"><?php esc_html_e( 'Players earn this competition\'s LFW tickets only by answering quiz questions correctly (Section 9). Ticket stock and draw date come from the Lottery product settings.', 'nera-strikeawin' ); ?></span>
				</p>
				<p class="form-field">
					<label for="saw_is_free"><?php esc_html_e( 'Free competition', 'nera-strikeawin' ); ?></label>
					<input type="checkbox" class="checkbox" name="saw_is_free" id="saw_is_free" value="1" <?php checked( Nera_SAW_Competition_Config::is_free( $product_id ), true ); ?> />
					<span class="description"><?php esc_html_e( 'Entered by one free quiz per person, never bought: it cannot be added to the basket, is left out of the paid lists and has its own page (Free).', 'nera-strikeawin' ); ?></span>
				</p>
				<?php $saw_live_draw = Nera_SAW_Free::live_draw_date( $product_id ); ?>
				<p class="form-field saw-field-live-draw">
					<label for="saw_live_draw_date"><?php esc_html_e( 'Live draw date', 'nera-strikeawin' ); ?></label>
					<input type="datetime-local" name="saw_live_draw_date" id="saw_live_draw_date" value="<?php echo esc_attr( $saw_live_draw ? wp_date( 'Y-m-d\\TH:i', $saw_live_draw ) : '' ); ?>" />
					<span class="description"><?php esc_html_e( 'Free competitions only, in site time. Leave empty while the draw date is not set: the Free page then says it is to be confirmed.', 'nera-strikeawin' ); ?></span>
				</p>
				<p class="form-field">
					<label for="saw_quiz_type"><?php esc_html_e( 'Quiz type', 'nera-strikeawin' ); ?></label>
					<select id="saw_quiz_type" name="saw_quiz_type" class="select short" style="width:180px">
						<option value="per_question" <?php selected( $config['quiz_type'], 'per_question' ); ?>><?php esc_html_e( 'Timeout per question', 'nera-strikeawin' ); ?></option>
						<?php /* Type 2 (whole-quiz period) is built but withheld from live use pending Lewis sign-off. */ ?>
					</select>
				</p>
				<p class="form-field saw-field-whole-period" style="display:none">
					<label for="saw_total_time"><?php esc_html_e( 'Total time (minutes)', 'nera-strikeawin' ); ?></label>
					<input type="number" name="saw_total_time" id="saw_total_time" min="0" value="<?php echo (int) $config['total_time']; ?>" <?php disabled( 'whole_period' !== $config['quiz_type'] ); ?> />
					<span class="description"><?php esc_html_e( 'Whole-quiz timing (not available for live competitions yet).', 'nera-strikeawin' ); ?></span>
				</p>
			</div>

			<div class="options_group">
				<p class="form-field">
					<label><?php esc_html_e( 'ShortCode', 'nera-strikeawin' ); ?></label>
					<span class="saw-shortcode-box" title="<?php esc_attr_e( 'Click to copy', 'nera-strikeawin' ); ?>">
						<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
						<code><?php echo esc_html( sprintf( '[strikeawin_quiz id="%d"]', $product_id ) ); ?></code>
					</span>
					<span class="description"><?php esc_html_e( 'Embeds this competition\'s quiz on any page — every tier the player has runs on gets a Start card. The id is only needed off the site\'s own Play page; there, the page\'s own link already says which competition.', 'nera-strikeawin' ); ?></span>
				</p>
				<?php
				$saw_sc_overrides = isset( $config['tier_overrides'] ) && is_array( $config['tier_overrides'] ) ? $config['tier_overrides'] : array();
				$saw_sc_tiers     = array();
				foreach ( Nera_SAW_Constants::global_tiers() as $saw_sc_tier ) {
					$saw_sc_key = (string) $saw_sc_tier['key'];
					$saw_sc_ov  = isset( $saw_sc_overrides[ $saw_sc_key ] ) && is_array( $saw_sc_overrides[ $saw_sc_key ] ) ? $saw_sc_overrides[ $saw_sc_key ] : array();
					if ( isset( $saw_sc_ov['enabled'] ) && empty( $saw_sc_ov['enabled'] ) ) {
						continue;
					}
					$saw_sc_tiers[] = $saw_sc_tier;
				}
				?>
				<?php if ( $saw_sc_tiers ) : ?>
					<p class="form-field">
						<label><?php esc_html_e( 'Per tier', 'nera-strikeawin' ); ?></label>
						<?php foreach ( $saw_sc_tiers as $saw_sc_tier ) : ?>
							<span class="saw-shortcode-box" title="<?php esc_attr_e( 'Click to copy', 'nera-strikeawin' ); ?>" style="margin:0 8px 8px 0">
								<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
								<code><?php echo esc_html( sprintf( '[strikeawin_quiz id="%d" tier="%s"]', $product_id, $saw_sc_tier['key'] ) ); ?></code>
							</span>
						<?php endforeach; ?>
						<span class="description"><?php esc_html_e( 'Shows only that tier\'s Start card, for embedding a single tier\'s quiz on its own.', 'nera-strikeawin' ); ?></span>
					</p>
				<?php endif; ?>
			</div>

			<div class="options_group">
				<?php
				/*
				 * Per-competition Quiz Method. Blank is "inherit", and the label
				 * names the global value so an administrator can see what
				 * inheriting actually means without opening Settings in another
				 * tab. Whether the run shows stages follows from this, so the
				 * description says so — it is the part people are surprised by.
				 */
				$saw_global_quiz   = Nera_SAW_Mode::quiz_method();
				$saw_quiz_choices  = Nera_SAW_Mode::quiz_methods();
				$saw_quiz_override = isset( $config['quiz_method'] ) ? (string) $config['quiz_method'] : Nera_SAW_Mode::INHERIT;
				?>
				<p class="form-field">
					<label for="saw_name_ru"><?php esc_html_e( 'Name in Russian', 'nera-strikeawin' ); ?></label>
					<input type="text" name="saw_name_ru" id="saw_name_ru" class="short" style="width:260px"
						value="<?php echo esc_attr( isset( $config['name_ru'] ) ? $config['name_ru'] : '' ); ?>" />
					<span class="description"><?php esc_html_e( 'Shown instead of the title on the Russian screens. Leave empty to use the title.', 'nera-strikeawin' ); ?></span>
				</p>
				<p class="form-field">
					<label for="saw_market_value"><?php esc_html_e( 'Market value (£)', 'nera-strikeawin' ); ?></label>
					<input type="number" min="0" step="any" name="saw_market_value" id="saw_market_value" class="short" style="width:180px"
						value="<?php echo esc_attr( isset( $config['market_value'] ) ? $config['market_value'] : '' ); ?>"
						placeholder="13000" />
					<span class="description"><?php esc_html_e( 'What the prize is worth on the market today, in pounds. Shown on the competition cards as Market value (Cash prize for a cash competition). It is not the price of a run. Leave empty to show nothing.', 'nera-strikeawin' ); ?></span>
				</p>
				<p class="form-field">
					<label for="saw_cash_alternative"><?php esc_html_e( 'Cash alternative', 'nera-strikeawin' ); ?></label>
					<input type="text" name="saw_cash_alternative" id="saw_cash_alternative" class="short" style="width:180px"
						value="<?php echo esc_attr( isset( $config['cash_alternative'] ) ? $config['cash_alternative'] : '' ); ?>"
						placeholder="<?php esc_attr_e( '£28,000', 'nera-strikeawin' ); ?>" />
					<span class="description"><?php esc_html_e( 'Shown on the competition page as what the winner may take instead of the prize. Printed exactly as typed — leave empty to hide the row.', 'nera-strikeawin' ); ?></span>
				</p>
				<p class="form-field">
					<label for="saw_quiz_method"><?php esc_html_e( 'Quiz Method', 'nera-strikeawin' ); ?></label>
					<select name="saw_quiz_method" id="saw_quiz_method" class="short" style="width:260px">
						<option value="" <?php selected( $saw_quiz_override, Nera_SAW_Mode::INHERIT ); ?>>
							<?php
							/* translators: %s: the global Quiz Method label. */
							echo esc_html( sprintf( __( 'Inherit global — %s', 'nera-strikeawin' ), $saw_quiz_choices[ $saw_global_quiz ] ) );
							?>
						</option>
						<?php foreach ( $saw_quiz_choices as $saw_key => $saw_label ) : ?>
							<option value="<?php echo esc_attr( $saw_key ); ?>" <?php selected( $saw_quiz_override, $saw_key ); ?>><?php echo esc_html( $saw_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="description"><?php esc_html_e( 'Ladder runs the levels in stages, easy to hard, and the competition page shows a stage for each. Random mixes them across the run, so there are no stages to show — only how many questions come from each level.', 'nera-strikeawin' ); ?></span>
				</p>
				<?php
				// Pay sheet switches: blank inherits Settings > Checkout, named in the label.
				// Each row: label, global value, then the words for on and off.
				$saw_on_off   = array( __( 'On', 'nera-strikeawin' ), __( 'Off', 'nera-strikeawin' ) );
				$saw_switches = array(
					'checkout_show_country'       => array_merge( array( __( 'Ask for country', 'nera-strikeawin' ), Nera_SAW_Checkout::show_country() ), $saw_on_off ),
					'checkout_show_last_name'     => array( __( 'Last name field', 'nera-strikeawin' ), Nera_SAW_Checkout::show_last_name(), __( 'Show', 'nera-strikeawin' ), __( 'Hide', 'nera-strikeawin' ) ),
					'checkout_last_name_required' => array_merge( array( __( 'Last name required', 'nera-strikeawin' ), Nera_SAW_Checkout::last_name_required() ), $saw_on_off ),
					'checkout_show_summary_facts' => array( __( 'Pay sheet facts list', 'nera-strikeawin' ), Nera_SAW_Checkout::show_summary_facts(), __( 'Show', 'nera-strikeawin' ), __( 'Hide', 'nera-strikeawin' ) ),
				);
				foreach ( $saw_switches as $saw_key => $saw_switch ) :
					$saw_own = isset( $config[ $saw_key ] ) ? (string) $config[ $saw_key ] : '';
					?>
					<p class="form-field">
						<label for="saw_<?php echo esc_attr( $saw_key ); ?>"><?php echo esc_html( $saw_switch[0] ); ?></label>
						<select name="saw_<?php echo esc_attr( $saw_key ); ?>" id="saw_<?php echo esc_attr( $saw_key ); ?>" class="short" style="width:260px">
							<option value="" <?php selected( $saw_own, '' ); ?>>
								<?php
								/* translators: %s: the global value, e.g. On or Off. */
								echo esc_html( sprintf( __( 'Inherit global — %s', 'nera-strikeawin' ), $saw_switch[1] ? $saw_switch[2] : $saw_switch[3] ) );
								?>
							</option>
							<option value="1" <?php selected( $saw_own, '1' ); ?>><?php echo esc_html( $saw_switch[2] ); ?></option>
							<option value="0" <?php selected( $saw_own, '0' ); ?>><?php echo esc_html( $saw_switch[3] ); ?></option>
						</select>
					</p>
				<?php endforeach; ?>
				<?php
				// Result screen blocks: inherit the global list, or this
				// competition's own (which may be none ticked).
				$saw_result_own    = isset( $config['result_display'] ) && is_array( $config['result_display'] );
				$saw_result_global = Nera_SAW_Constants::result_display();
				$saw_result_blocks = Nera_SAW_Constants::result_blocks();
				$saw_result_list   = $saw_result_own ? $config['result_display'] : $saw_result_global;
				$saw_result_names  = $saw_result_global;
				?>
				<fieldset class="form-field saw-result-display">
					<legend><?php esc_html_e( 'Result screen', 'nera-strikeawin' ); ?></legend>
					<label style="display:block;margin:0 0 4px"><input type="radio" name="saw_result_display_mode" value="inherit" <?php checked( ! $saw_result_own ); ?> />
						<?php
						/* translators: %s: comma-separated block keys of the global setting, or "none". */
						echo esc_html( sprintf( __( 'Inherit global (%s)', 'nera-strikeawin' ), $saw_result_names ? implode( ', ', $saw_result_names ) : __( 'none', 'nera-strikeawin' ) ) );
						?>
					</label>
					<label style="display:block;margin:0 0 4px"><input type="radio" name="saw_result_display_mode" value="own" <?php checked( $saw_result_own ); ?> /> <?php esc_html_e( 'Use this competition\'s own choice:', 'nera-strikeawin' ); ?></label>
					<?php foreach ( $saw_result_blocks as $saw_block => $saw_block_label ) : ?>
						<label style="display:block;margin:0 0 4px 24px"><input type="checkbox" name="saw_result_display[]" value="<?php echo esc_attr( $saw_block ); ?>" <?php checked( in_array( $saw_block, $saw_result_list, true ) ); ?> /> <?php echo esc_html( $saw_block_label ); ?></label>
					<?php endforeach; ?>
					<span class="description"><?php esc_html_e( 'Optional blocks on the screen a player sees after a run. The boxes apply only with this competition\'s own choice.', 'nera-strikeawin' ); ?></span>
				</fieldset>
				<p class="form-field">
					<label for="saw_share_link_days"><?php esc_html_e( 'Share link days', 'nera-strikeawin' ); ?></label>
					<input type="number" min="1" step="1" name="saw_share_link_days" id="saw_share_link_days" class="short" style="width:120px"
						value="<?php echo esc_attr( isset( $config['share_link_days'] ) ? $config['share_link_days'] : '' ); ?>"
						placeholder="<?php echo esc_attr( (string) Nera_SAW_Share::days() ); ?>" />
					<span class="description">
						<?php
						/* translators: %d: the global number of days. */
						echo esc_html( sprintf( __( 'How long a shared result link works. Leave empty to inherit the global setting (%d days). The draw ends every link sooner.', 'nera-strikeawin' ), (int) Nera_SAW_Share::days() ) );
						?>
					</span>
				</p>
			</div>

			<div class="options_group">
				<p class="form-field"><label><?php esc_html_e( 'Questions per level + tickets', 'nera-strikeawin' ); ?></label>
					<span class="description"><?php esc_html_e( 'Questions are drawn from the bank matching this product\'s categories and the current language. Levels come from Strike And Win → Difficulty Ladder.', 'nera-strikeawin' ); ?></span></p>
				<table class="widefat" style="max-width:640px;margin:0 12px 12px;">
					<thead><tr><th><?php esc_html_e( 'Level', 'nera-strikeawin' ); ?></th><th><?php esc_html_e( 'Questions', 'nera-strikeawin' ); ?></th><th><?php esc_html_e( 'Tickets (blank = default)', 'nera-strikeawin' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( Nera_SAW_Constants::ladder() as $lv ) : ?>
						<?php
						$count  = isset( $config['distribution'][ $lv['key'] ] ) ? (int) $config['distribution'][ $lv['key'] ] : 0;
						$reward = isset( $config['level_rewards'][ $lv['key'] ] ) ? $config['level_rewards'][ $lv['key'] ] : '';
						$dot    = Nera_SAW_Constants::level_color( $lv['key'] );
						?>
						<tr>
							<td><span class="saw-dot" style="background:<?php echo esc_attr( $dot ); ?>"></span><?php echo esc_html( $lv['label'] ); ?></td>
							<td><input type="number" min="0" name="saw_dist[<?php echo esc_attr( $lv['key'] ); ?>]" value="<?php echo (int) $count; ?>" style="width:80px" /></td>
							<td><input type="number" min="1" name="saw_reward[<?php echo esc_attr( $lv['key'] ); ?>]" value="<?php echo esc_attr( $reward ); ?>" placeholder="<?php echo (int) $lv['reward']; ?>" style="width:80px" /></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="options_group">
				<p class="form-field"><label><?php esc_html_e( 'Tiers', 'nera-strikeawin' ); ?></label>
					<span class="description"><?php esc_html_e( 'Tiers come from Strike And Win → Settings. Enable/disable them here and override price, multiplier or ceiling for this competition (blank = use the global value). Multiplier scales tickets won, never chance. Ceiling = max tickets won at this tier for this competition (0 = no cap).', 'nera-strikeawin' ); ?></span></p>
				<table class="widefat" style="max-width:760px;margin:0 12px 12px;">
					<thead><tr>
						<th><?php esc_html_e( 'Tier', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Enabled', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Price', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Multiplier', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Ceiling', 'nera-strikeawin' ); ?></th>
					</tr></thead>
					<tbody>
					<?php
					$overrides = isset( $config['tier_overrides'] ) && is_array( $config['tier_overrides'] ) ? $config['tier_overrides'] : array();
					foreach ( Nera_SAW_Constants::global_tiers() as $g ) :
						$key       = (string) $g['key'];
						$ov        = isset( $overrides[ $key ] ) && is_array( $overrides[ $key ] ) ? $overrides[ $key ] : array();
						$enabled   = ! isset( $ov['enabled'] ) || ! empty( $ov['enabled'] );
						$status    = self::tier_status_for( $config, $product_id, $key, $g );
						$dot_class = 'saw-dot--' . $status['status'];
						$title     = $status['title'];
						?>
						<tr>
							<td><span class="saw-dot <?php echo esc_attr( $dot_class ); ?>" title="<?php echo esc_attr( $title ); ?>"></span><?php echo esc_html( $g['label'] ); ?> <code><?php echo esc_html( $key ); ?></code></td>
							<td><input type="checkbox" name="saw_tier_ov[<?php echo esc_attr( $key ); ?>][enabled]" value="1" <?php checked( $enabled, true ); ?> /></td>
							<td><input type="number" step="0.01" min="0" name="saw_tier_ov[<?php echo esc_attr( $key ); ?>][price]" value="<?php echo esc_attr( isset( $ov['price'] ) ? $ov['price'] : '' ); ?>" placeholder="<?php echo esc_attr( $g['price'] ); ?>" style="width:90px" /></td>
							<td><input type="number" min="1" name="saw_tier_ov[<?php echo esc_attr( $key ); ?>][multiplier]" value="<?php echo esc_attr( isset( $ov['multiplier'] ) ? $ov['multiplier'] : '' ); ?>" placeholder="<?php echo (int) $g['multiplier']; ?>" style="width:80px" /></td>
							<td><input type="number" min="0" name="saw_tier_ov[<?php echo esc_attr( $key ); ?>][ceiling]" value="<?php echo esc_attr( isset( $ov['ceiling'] ) ? $ov['ceiling'] : '' ); ?>" placeholder="<?php echo (int) $g['ceiling']; ?>" style="width:80px" /></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description" style="margin:0 12px 12px;">
					<span class="saw-dot saw-dot--green"></span> <?php esc_html_e( 'available', 'nera-strikeawin' ); ?>
					&nbsp; <span class="saw-dot saw-dot--orange"></span> <?php esc_html_e( 'almost at ceiling (hidden on frontend)', 'nera-strikeawin' ); ?>
					&nbsp; <span class="saw-dot saw-dot--red"></span> <?php esc_html_e( 'ceiling reached', 'nera-strikeawin' ); ?>
				</p>
			</div>

			<?php self::draw_panel( $product_id, $config ); ?>
		</div>
		<?php
	}

	/**
	 * Offline draw entry: a prize table (one row per prize, each with the
	 * ticket number(s) an offline draw actually picked) and a "Draw closed"
	 * checkbox that, once saved, awards every pending number and marks the
	 * competition drawn. See `Nera_SAW_Draw_Prizes`'s own docblock for the
	 * full reasoning (why this exists alongside lottery-for-woocommerce's
	 * own draw, why prizes aren't auto-fulfilled the way instant-win's are).
	 *
	 * @param int   $product_id Product ID.
	 * @param array $config     Resolved config (has 'draw_closed' and 'prizes').
	 */
	private static function draw_panel( $product_id, array $config ) {
		// Reflects reality (lty_lottery_status), not just this feature's own
		// flag — a competition can already read as drawn by some other means
		// (an actual pre-existing lottery-for-woocommerce draw, or test-data
		// meta set directly) and the checkbox must not show unchecked under
		// a front end that already calls it closed.
		$draw_closed = Nera_SAW_Draw_Prizes::is_closed( $product_id, $config );
		$prizes      = isset( $config['prizes'] ) && is_array( $config['prizes'] ) ? $config['prizes'] : array();
		?>
		<div class="options_group saw-draw-panel">
			<p class="form-field">
				<label for="saw_draw_closed"><?php esc_html_e( 'Draw closed — entries drawn offline', 'nera-strikeawin' ); ?></label>
				<input type="checkbox" class="checkbox" name="saw_draw_closed" id="saw_draw_closed" value="1" <?php checked( $draw_closed, true ); ?> />
				<span class="description"><?php esc_html_e( 'Stops new runs and marks the competition drawn (the same status Draw results and the account hub already read). Saving with this on awards every prize row below against the numbers an offline draw actually picked — do this once the physical draw has happened.', 'nera-strikeawin' ); ?></span>
			</p>

			<p class="form-field">
				<label><?php esc_html_e( 'Prizes', 'nera-strikeawin' ); ?></label>
				<span class="description"><?php esc_html_e( 'One row per prize. A prize can have more than one winning entry number (e.g. three runner-up prizes of the same kind — one row, three numbers). Numbers are checked against this competition\'s own minted entries when you save; the owner is never shown here.', 'nera-strikeawin' ); ?></span>
			</p>
			<table class="widefat saw-draw-prizes" style="max-width:900px;margin:0 12px 12px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Prize', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Type', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Gift product ID', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Coupon amount', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Winning entry number(s)', 'nera-strikeawin' ); ?></th>
						<th><?php esc_html_e( 'Awarded', 'nera-strikeawin' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $prizes as $saw_row ) : ?>
						<?php self::draw_prize_row( $saw_row ); ?>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p style="margin:0 12px 12px;">
				<button type="button" class="button saw-draw-prizes__add"><?php esc_html_e( '+ Add prize', 'nera-strikeawin' ); ?></button>
			</p>
			<template id="saw-draw-prize-row-template">
				<table><tbody>
				<?php self::draw_prize_row( array() ); ?>
				</tbody></table>
			</template>
		</div>
		<?php
	}

	/**
	 * One prize row (used both for an existing row and the blank JS template).
	 *
	 * Each row's fields are keyed by its own stable `id` (`saw_prize[<id>]
	 * [...]`) rather than a plain numeric index — a numeric index would
	 * collide across rows once the JS template (which has no real id yet)
	 * clones itself more than once on one page. The template row instead
	 * carries the literal placeholder `__i__`, which the "Add prize" script
	 * replaces with a freshly generated id on each click.
	 *
	 * @param array  $row Prize row (empty array for a blank template row).
	 * @param string $key Explicit array key to use; defaults to the row's own id, or '__i__' for the template.
	 */
	private static function draw_prize_row( array $row, $key = '' ) {
		$name       = isset( $row['name'] ) ? (string) $row['name'] : '';
		$name_ru    = isset( $row['name_ru'] ) ? (string) $row['name_ru'] : '';
		$type       = isset( $row['prize_type'] ) && 'coupon' === $row['prize_type'] ? 'coupon' : 'product';
		$product_id = isset( $row['gift_product_id'] ) ? (int) $row['gift_product_id'] : 0;
		$amount     = isset( $row['coupon_amount'] ) && '' !== $row['coupon_amount'] ? (float) $row['coupon_amount'] : '';
		$numbers    = isset( $row['ticket_numbers'] ) && is_array( $row['ticket_numbers'] ) ? implode( ', ', $row['ticket_numbers'] ) : '';
		$awarded    = isset( $row['awarded'] ) && is_array( $row['awarded'] ) ? count( $row['awarded'] ) : 0;
		$total      = isset( $row['ticket_numbers'] ) && is_array( $row['ticket_numbers'] ) ? count( $row['ticket_numbers'] ) : 0;
		if ( '' === $key ) {
			$key = isset( $row['id'] ) && '' !== $row['id'] ? (string) $row['id'] : '__i__';
		}
		?>
		<tr class="saw-draw-prizes__row">
			<td>
				<input type="hidden" name="saw_prize[<?php echo esc_attr( $key ); ?>][id]" value="<?php echo esc_attr( isset( $row['id'] ) ? $row['id'] : '' ); ?>" />
				<input type="text" name="saw_prize[<?php echo esc_attr( $key ); ?>][name]" value="<?php echo esc_attr( $name ); ?>" style="width:100%" placeholder="<?php esc_attr_e( 'e.g. £500 cash', 'nera-strikeawin' ); ?>" />
				<input type="text" name="saw_prize[<?php echo esc_attr( $key ); ?>][name_ru]" value="<?php echo esc_attr( $name_ru ); ?>" style="width:100%;margin-top:4px" placeholder="<?php esc_attr_e( 'Name in Russian', 'nera-strikeawin' ); ?>" aria-label="<?php esc_attr_e( 'Name in Russian', 'nera-strikeawin' ); ?>" />
			</td>
			<td>
				<select name="saw_prize[<?php echo esc_attr( $key ); ?>][prize_type]">
					<option value="product" <?php selected( $type, 'product' ); ?>><?php esc_html_e( 'Gift product', 'nera-strikeawin' ); ?></option>
					<option value="coupon" <?php selected( $type, 'coupon' ); ?>><?php esc_html_e( 'Coupon', 'nera-strikeawin' ); ?></option>
				</select>
			</td>
			<td><input type="number" min="0" name="saw_prize[<?php echo esc_attr( $key ); ?>][gift_product_id]" value="<?php echo esc_attr( $product_id ? $product_id : '' ); ?>" style="width:90px" /></td>
			<td><input type="number" min="0" step="0.01" name="saw_prize[<?php echo esc_attr( $key ); ?>][coupon_amount]" value="<?php echo esc_attr( '' !== $amount ? $amount : '' ); ?>" style="width:90px" /></td>
			<td><input type="text" name="saw_prize[<?php echo esc_attr( $key ); ?>][ticket_numbers]" value="<?php echo esc_attr( $numbers ); ?>" style="width:100%" placeholder="<?php esc_attr_e( 'e.g. 48, 1902, 3310', 'nera-strikeawin' ); ?>" /></td>
			<td>
				<?php if ( $total > 0 ) : ?>
					<?php
					printf(
						/* translators: 1: numbers already awarded, 2: total numbers on this row */
						esc_html__( '%1$d / %2$d', 'nera-strikeawin' ),
						(int) $awarded,
						(int) $total
					);
					?>
				<?php endif; ?>
			</td>
			<td><button type="button" class="button-link-delete saw-draw-prizes__remove"><?php esc_html_e( 'Remove', 'nera-strikeawin' ); ?></button></td>
		</tr>
		<?php
	}

	/**
	 * Compute a tier's ceiling status for the product editor circle, using the
	 * global tier + any competition override (independent of enable/disable).
	 *
	 * @param array  $config     Resolved config.
	 * @param int    $product_id Product ID.
	 * @param string $key        Tier key.
	 * @param array  $global     Global tier row.
	 * @return array { status, title }
	 */
	private static function tier_status_for( array $config, $product_id, $key, array $global ) {
		$overrides = isset( $config['tier_overrides'][ $key ] ) && is_array( $config['tier_overrides'][ $key ] ) ? $config['tier_overrides'][ $key ] : array();
		$mult      = ( isset( $overrides['multiplier'] ) && '' !== $overrides['multiplier'] ) ? max( 1, (int) $overrides['multiplier'] ) : max( 1, (int) $global['multiplier'] );
		$ceiling   = ( isset( $overrides['ceiling'] ) && '' !== $overrides['ceiling'] ) ? max( 0, (int) $overrides['ceiling'] ) : max( 0, (int) $global['ceiling'] );

		$base = 0;
		foreach ( (array) $config['distribution'] as $lk => $c ) {
			$base += (int) $c * Nera_SAW_Competition_Config::effective_reward( $config, $lk );
		}
		$per_run = $base * $mult;

		if ( $ceiling <= 0 ) {
			return array( 'status' => 'green', 'title' => __( 'No ceiling', 'nera-strikeawin' ) );
		}
		$won       = Nera_SAW_Competition_Config::tickets_won_for_tier( (int) $product_id, $key );
		$remaining = $ceiling - $won;
		if ( $remaining <= 0 ) {
			$status = 'red';
		} elseif ( $remaining < $per_run ) {
			$status = 'orange';
		} else {
			$status = 'green';
		}
		/* translators: 1: tickets won, 2: ceiling, 3: per-run max */
		$title = sprintf( __( 'Won %1$d of %2$d (per run up to %3$d)', 'nera-strikeawin' ), $won, $ceiling, $per_run );
		return array( 'status' => $status, 'title' => $title );
	}

	/**
	 * Save (on lottery products). Marks a competition when the quiz toggle is on.
	 *
	 * @param int $post_id Product ID.
	 */
	public static function save( $post_id ) {
		if ( ! isset( $_POST['woocommerce_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		delete_transient( Nera_SAW_Question_Bank::BANK_DEPTH_CACHE . (int) $post_id );

		// If our field wasn't present at all (non-lottery product), do nothing.
		if ( ! isset( $_POST['saw_quiz_type'] ) && ! isset( $_POST['saw_quiz_enabled'] ) && ! isset( $_POST['saw_dist'] )
			&& ! isset( $_POST['saw_draw_closed'] ) && ! isset( $_POST['saw_prize'] ) && ! isset( $_POST['saw_is_free'] )
		) {
			return;
		}

		// Free or paid: independent of the quiz switch below, so it is saved either way.
		if ( ! empty( $_POST['saw_is_free'] ) ) {
			update_post_meta( $post_id, Nera_SAW_Competition_Config::META_IS_FREE, '1' );
		} else {
			delete_post_meta( $post_id, Nera_SAW_Competition_Config::META_IS_FREE );
		}

		// The live draw date belongs to free competitions only; a paid draw follows the Lottery end date.
		if ( empty( $_POST['saw_is_free'] ) ) {
			delete_post_meta( $post_id, Nera_SAW_Free::META_LIVE_DRAW );
		} elseif ( isset( $_POST['saw_live_draw_date'] ) ) {
			Nera_SAW_Free::save_live_draw_date( $post_id, sanitize_text_field( wp_unslash( $_POST['saw_live_draw_date'] ) ) );
		}

		$existing    = Nera_SAW_Competition_Config::get( $post_id );
		$draw_fields = Nera_SAW_Draw_Prizes::save_from_request( $post_id, $existing );

		if ( empty( $_POST['saw_quiz_enabled'] ) ) {
			Nera_SAW_Competition_Config::set_competition( $post_id, false );
			// The draw/prize table is independent of quiz-earning being on —
			// persist it even when the quiz itself is being turned off.
			Nera_SAW_Competition_Config::save( $post_id, array_merge( $existing, $draw_fields ) );
			return;
		}

		$dist = array();
		foreach ( (array) ( $_POST['saw_dist'] ?? array() ) as $key => $count ) {
			$dist[ sanitize_key( $key ) ] = max( 0, (int) $count );
		}
		$rewards = array();
		foreach ( (array) ( $_POST['saw_reward'] ?? array() ) as $key => $reward ) {
			$reward = trim( (string) $reward );
			if ( '' !== $reward ) {
				$rewards[ sanitize_key( $key ) ] = max( 1, (int) $reward );
			}
		}
		// Per-competition tier overrides (keyed by the global tier key). A blank
		// price/multiplier/ceiling means "inherit the global value".
		$tier_overrides = array();
		$posted_ov      = (array) ( $_POST['saw_tier_ov'] ?? array() );
		$is_free        = ! empty( $_POST['saw_is_free'] );
		$price_refused  = false;
		foreach ( Nera_SAW_Constants::global_tiers() as $g ) {
			$key = (string) $g['key'];
			$row = isset( $posted_ov[ $key ] ) && is_array( $posted_ov[ $key ] ) ? $posted_ov[ $key ] : array();
			$ov  = array( 'enabled' => ! empty( $row['enabled'] ) );
			foreach ( array( 'price', 'multiplier', 'ceiling' ) as $field ) {
				$val = isset( $row[ $field ] ) ? trim( (string) $row[ $field ] ) : '';
				if ( '' !== $val && 'price' === $field && ! $is_free ) {
					$old = isset( $existing['tier_overrides'][ $key ]['price'] ) ? (float) $existing['tier_overrides'][ $key ]['price'] : null;
					if ( ! Nera_SAW_Constants::quiz_price_allowed( (float) $val, $old ) ) {
						$price_refused = true;
						if ( null !== $old ) {
							$ov['price'] = $old;
						}
						continue;
					}
				}
				if ( '' !== $val ) {
					$ov[ $field ] = 'price' === $field ? (float) $val : max( ( 'multiplier' === $field ? 1 : 0 ), (int) $val );
				}
			}
			$tier_overrides[ $key ] = $ov;
		}
		if ( $price_refused && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			WC_Admin_Meta_Boxes::add_error( Nera_SAW_Constants::quiz_price_refused_message() );
		}

		$quiz_type    = isset( $_POST['saw_quiz_type'] ) ? sanitize_key( wp_unslash( $_POST['saw_quiz_type'] ) ) : 'per_question';
		if ( 'per_question' !== $quiz_type ) {
			$quiz_type = 'per_question';
		}

		$total_time = isset( $_POST['saw_total_time'] ) ? max( 0, (int) $_POST['saw_total_time'] ) : (int) $existing['total_time'];

		$config = array(
			'enabled'        => true,
			'quiz_type'      => $quiz_type,
			'cash_alternative' => isset( $_POST['saw_cash_alternative'] ) ? sanitize_text_field( wp_unslash( $_POST['saw_cash_alternative'] ) ) : '',
			'name_ru'        => isset( $_POST['saw_name_ru'] ) ? sanitize_text_field( wp_unslash( $_POST['saw_name_ru'] ) ) : '',
			'market_value'   => isset( $_POST['saw_market_value'] ) ? sanitize_text_field( wp_unslash( $_POST['saw_market_value'] ) ) : '',
			'quiz_method'    => Nera_SAW_Mode::sanitize_quiz_method_override(
				isset( $_POST['saw_quiz_method'] ) ? wp_unslash( $_POST['saw_quiz_method'] ) : Nera_SAW_Mode::INHERIT
			),
			'result_display' => ( isset( $_POST['saw_result_display_mode'] ) && 'own' === $_POST['saw_result_display_mode'] )
				? Nera_SAW_Constants::sanitize_result_display( isset( $_POST['saw_result_display'] ) ? (array) wp_unslash( $_POST['saw_result_display'] ) : array() )
				: '',
			'share_link_days' => isset( $_POST['saw_share_link_days'] ) ? sanitize_text_field( wp_unslash( $_POST['saw_share_link_days'] ) ) : '',
			'checkout_show_country'       => Nera_SAW_Competition_Config::sanitize_switch_override( isset( $_POST['saw_checkout_show_country'] ) ? wp_unslash( $_POST['saw_checkout_show_country'] ) : '' ),
			'checkout_show_last_name'     => Nera_SAW_Competition_Config::sanitize_switch_override( isset( $_POST['saw_checkout_show_last_name'] ) ? wp_unslash( $_POST['saw_checkout_show_last_name'] ) : '' ),
			'checkout_last_name_required' => Nera_SAW_Competition_Config::sanitize_switch_override( isset( $_POST['saw_checkout_last_name_required'] ) ? wp_unslash( $_POST['saw_checkout_last_name_required'] ) : '' ),
			'checkout_show_summary_facts' => Nera_SAW_Competition_Config::sanitize_switch_override( isset( $_POST['saw_checkout_show_summary_facts'] ) ? wp_unslash( $_POST['saw_checkout_show_summary_facts'] ) : '' ),
			'total_time'     => $total_time,
			'distribution'   => $dist,
			'level_rewards'  => $rewards,
			'tier_overrides' => $tier_overrides,
			'draw_closed'    => $draw_fields['draw_closed'],
			'prizes'         => $draw_fields['prizes'],
		);

		Nera_SAW_Competition_Config::save( $post_id, $config );
		Nera_SAW_Competition_Config::set_competition( $post_id, true );
	}
}
