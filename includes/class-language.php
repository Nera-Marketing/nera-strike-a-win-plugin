<?php
/**
 * What languages this site actually serves, and which one is being served now.
 *
 * Step L1 of [docs/LANGUAGE-PLAN.md](../docs/LANGUAGE-PLAN.md). Everything else in
 * the multilingual workstream reads this and nothing else asks Polylang directly,
 * so there is one answer to "is this site multilingual?" rather than a different
 * one at every call site.
 *
 * DEGRADE TO SILENCE
 * ------------------
 * A missing multilingual plugin is not a fault. Strike And Win is monolingual by
 * default and ships to sites that will never install Polylang, so every method here
 * answers plainly when there is no engine: no languages, not multilingual, English.
 * Nothing here assumes Polylang's functions exist, and nothing raises a notice when
 * they do not — see §3 of the plan.
 *
 * WHY POLYLANG IS ASKED RATHER THAN MIRRORED
 * ------------------------------------------
 * Polylang owns the list of languages; this plugin owns how far they reach. Keeping
 * a second copy of the language list would be a second thing to get out of step.
 * See [ADR 0028](../docs/adr/0028-polylang-owns-the-languages-strike-a-win-owns-the-reach.md).
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Language
 */
class Nera_SAW_Language {

	/**
	 * What a site with no multilingual plugin is serving.
	 */
	const FALLBACK = 'en';

	/**
	 * The query argument the header toggle uses to switch language.
	 */
	const SWITCH_ARG = 'saw_lang';

	/**
	 * Is this request the WooCommerce My Account page (any endpoint — login/
	 * register when signed out, orders/addresses/payment-methods/wallet/
	 * spending-limit/account-status when signed in)?
	 *
	 * `Nera_SAW_Router::is_standalone_screen()` answers a narrower question —
	 * a bespoke SAW route, or a page carrying this plugin's own page-template
	 * meta — and WooCommerce's native My Account page is neither: it is a
	 * plain page with the `[woocommerce_my_account]` shortcode, with no SAW
	 * route and no SAW template meta of its own, confirmed by checking this
	 * install's own `myaccount` page directly. Every `gettext`/`ngettext`
	 * filter below that targets this page (the login/register screen, the
	 * sibling wallet/spending-limit/self-exclusion panels, the orders/
	 * addresses/payment-methods chrome) was gated on
	 * `is_standalone_screen()` alone and so never actually fired there —
	 * found by curling the account-status and edit-account endpoints with an
	 * authenticated cookie and `saw_lang=ru` and seeing English throughout,
	 * including strings PR3/PR4 already believed shipped (`'My account'`,
	 * `'My Wallet'`). `is_account_page()` is WooCommerce's own canonical
	 * check for exactly this page, on any of its endpoints, signed in or not.
	 *
	 * @return bool
	 */
	protected static function is_account_screen() {
		if ( class_exists( 'Nera_SAW_Router' ) && Nera_SAW_Router::is_standalone_screen() ) {
			return true;
		}

		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return true;
		}

		/*
		 * Same gap, found again on a second page: the checkout page is a
		 * plain WooCommerce page too, with no SAW route and no SAW template
		 * meta of its own, so `is_standalone_screen()` misses it exactly
		 * the way it missed My Account — confirmed the same way, via a
		 * screenshot showing "Place order", the billing field labels and
		 * the order-review totals all still English despite already being
		 * in `self::saw_ru_strings()`'s/this file's own maps. `is_checkout()`
		 * is WooCommerce's own canonical check, true on the checkout page
		 * and the order-received ("thank you") page both.
		 */
		return function_exists( 'is_checkout' ) && is_checkout();
	}

	/**
	 * The pay sheet is drawn, and posts its order, over AJAX, where no screen check
	 * holds; both requests carry `saw_basket`.
	 *
	 * @return bool
	 */
	protected static function is_pay_sheet_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing display strings, not acting on input.
		return isset( $_REQUEST['saw_basket'] ) && '1' === (string) $_REQUEST['saw_basket'];
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		/*
		 * The question bank is managed by Polylang rather than by a taxonomy of its
		 * own — answer 1 in §8 of the plan. A Russian question is not a translation
		 * of an English one, so the two are never paired; Polylang is happy to hold a
		 * post in one language with no counterpart, and the admin language column and
		 * filter come along for free.
		 *
		 * This supersedes the bespoke `saw_language` taxonomy of ADR 0024.
		 */
		add_filter( 'pll_get_post_types', array( __CLASS__, 'translate_questions' ), 10, 2 );

		if ( class_exists( 'Nera_SAW_Mode' ) && Nera_SAW_Mode::is_standalone() ) {
			add_filter( 'user_trailingslashit', array( __CLASS__, 'carry_current_language' ), 10, 1 );
			add_filter( 'woocommerce_get_endpoint_url', array( __CLASS__, 'merge_endpoint_query' ), 20, 1 );
			add_filter( 'gettext', array( __CLASS__, 'translate_age_gate_strings' ), 10, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_saw_strings' ), 10, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_loginreg_strings' ), 10, 3 );
			add_filter( 'woocommerce_order_details_status', array( __CLASS__, 'translate_order_status_sentence' ), 10, 2 );
			add_action( 'woocommerce_my_account_my_orders_column_order-date', array( __CLASS__, 'order_date_column' ) );
			add_filter( 'gettext', array( __CLASS__, 'translate_responsible_play_strings' ), 10, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_complaints_strings' ), 10, 3 );
			add_filter( 'fluentform/rendering_form', array( __CLASS__, 'translate_complaints_form' ) );
			add_filter( 'fluentform/validations', array( __CLASS__, 'translate_complaints_validations' ), 10, 2 );
			add_filter( 'fluentform/submission_message_parse', array( __CLASS__, 'translate_complaints_confirmation' ), 10, 4 );
			add_filter( 'gettext', array( __CLASS__, 'translate_player_protection_strings' ), 10, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_wallet_strings' ), 10, 3 );
			add_filter( 'woo_wallet_locate_template', array( __CLASS__, 'override_wallet_template' ), 99, 4 );
			add_filter( 'gettext', array( __CLASS__, 'translate_spending_limit_strings' ), 10, 3 );
			add_filter( 'acf/load_value/name=nera_sl_over_limit_message', array( __CLASS__, 'translate_spending_limit_over_message' ), 20, 3 );
			add_filter( 'acf/format_value/name=vc_footer_text', array( __CLASS__, 'translate_voluntary_code_footer' ), 20, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_voluntary_code_strings' ), 10, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_self_exclusion_strings' ), 10, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_theme_account_strings' ), 10, 3 );
			add_filter( 'gettext', array( __CLASS__, 'translate_theme_checkout_strings' ), 10, 3 );
			add_filter( 'ngettext', array( __CLASS__, 'translate_theme_checkout_plurals' ), 10, 5 );
			add_filter( 'woocommerce_locate_template', array( __CLASS__, 'override_theme_account_template' ), 100, 3 );
			add_filter( 'gettext_with_context', array( __CLASS__, 'translate_order_status_labels' ), 10, 4 );
			add_filter( 'woocommerce_gateway_title', array( __CLASS__, 'translate_gateway_titles' ), 5, 2 );
			add_filter( 'woocommerce_get_privacy_policy_text', array( __CLASS__, 'translate_privacy_policy_text' ), 10, 2 );
			add_filter( 'ngettext', array( __CLASS__, 'translate_saw_plurals' ), 10, 5 );
			add_filter( 'ngettext', array( __CLASS__, 'translate_woocommerce_plurals' ), 10, 5 );
			add_filter( 'gettext', array( __CLASS__, 'translate_instant_win_threshold_strings' ), 10, 3 );
			add_filter( 'ngettext', array( __CLASS__, 'translate_spending_limit_plurals' ), 10, 5 );
			add_filter( 'the_title', array( __CLASS__, 'translate_standalone_page_titles' ), 10, 2 );

			// See self::current()'s docblock (step 2) for why this needs a cookie
			// rather than the WooCommerce session this used at first.
			add_action( 'template_redirect', array( __CLASS__, 'remember_in_cookie' ) );
			add_action( 'wp_head', array( __CLASS__, 'cached_page_fallback' ), 1 );

			/*
			 * WooCommerce's own checkout form has no hidden saw_lang field either, so
			 * its AJAX submission carries no language — same problem as the two GET
			 * forms hidden_field() already covers. Nera_SAW_Standalone_Basket::
			 * stamp_context() stamps this same form with saw_basket, on the same
			 * hook, for the same reason.
			 */
			add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'hidden_field' ) );
		}
	}

	/**
	 * Translate the sibling age-shield plugin's own front-end strings (the age
	 * verification dialog, and the date-of-birth/phone fields it shares with the
	 * registration form) to whatever language `self::current()` says this request
	 * is being served in.
	 *
	 * That plugin calls WordPress's own `__()` at the site's real WordPress
	 * locale — confirmed `en_US` here — which `self::current()` never touches (see
	 * the class docblock: this plugin's reach stops at its own seeded content).
	 * Rather than teach a sibling plugin about this one, or duplicate its locale
	 * handling, a `gettext` filter scoped strictly to its text domain intercepts
	 * exactly the handful of strings its dialog and forms use and swaps them for
	 * a hand‑maintained Russian set — no .mo file, no locale switch, and no
	 * effect on any other plugin's or WordPress core's own translations.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_age_gate_strings( $translated, $original, $domain ) {
		if ( 'nera-dcms-age-gate' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'Age Verification' => 'Проверка возраста',
				'This site and its prize draws are only available to users aged %d and over. Please confirm your date of birth to continue.'
					=> 'Этот сайт и его призовые розыгрыши доступны только пользователям старше %d лет. Пожалуйста, подтвердите дату рождения, чтобы продолжить.',
				'Date of birth' => 'Дата рождения',
				'Phone number'  => 'Номер телефона',
				'Required'      => 'Обязательно',
				'Please enter your phone number.'      => 'Пожалуйста, введите номер телефона.',
				'Please enter a valid phone number.'   => 'Пожалуйста, введите корректный номер телефона.',
				'Please enter a valid date of birth.'  => 'Пожалуйста, укажите корректную дату рождения.',
				'Please select a valid day, month and year.' => 'Пожалуйста, выберите корректные день, месяц и год.',
				'Continue'   => 'Продолжить',
				'Close'      => 'Закрыть',
				'Verifying…' => 'Проверка…',
				'Something went wrong. Please try again.' => 'Что-то пошло не так. Пожалуйста, попробуйте снова.',
				'Sorry, you must be %d or over to take part in prize draws on this site.'
					=> 'Извините, вам должно быть не менее %d лет, чтобы участвовать в призовых розыгрышах на этом сайте.',
				'You must be %d or over to take part in prize draws on this site.'
					=> 'Вам должно быть не менее %d лет, чтобы участвовать в призовых розыгрышах на этом сайте.',
				'You must be %d or over to register and take part.'
					=> 'Вам должно быть не менее %d лет, чтобы зарегистрироваться и принять участие.',
				'You must be %d or over to create an account on this site.'
					=> 'Вам должно быть не менее %d лет, чтобы создать аккаунт на этом сайте.',
				'e.g. 07700 900123' => 'например, +7 900 123-45-67',
				'Day'   => 'День',
				'Month' => 'Месяц',
				'Year'  => 'Год',
				'January' => 'Январь', 'February' => 'Февраль', 'March' => 'Март', 'April' => 'Апрель',
				'May' => 'Май', 'June' => 'Июнь', 'July' => 'Июль', 'August' => 'Август',
				'September' => 'Сентябрь', 'October' => 'Октябрь', 'November' => 'Ноябрь', 'December' => 'Декабрь',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Translate the sibling responsible-play plugin's footer strip
	 * ("Need support with your play?" / "Help & support") on the section's
	 * own screens. Client finding #23: kept (not suppressed) on standalone by
	 * deliberate choice — see class-standalone-chrome.php — but nothing
	 * translated its domain before now. Also covers this domain's "Need
	 * support?" My Account nav item (`class-account.php`'s own menu-item
	 * filter) — found untranslated alongside the rest of that nav row's
	 * labels during the broader self-translate pass. `self::is_account_screen()`
	 * widens the original `is_standalone_screen()`-only guard just enough to
	 * reach that nav row too (see its own docblock for why), without
	 * loosening anything: still this plugin's own domain only, never
	 * hijacked on an unrelated main-site page.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_responsible_play_strings( $translated, $original, $domain ) {
		if ( 'nera-responsible-play-plugin' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'Need support with your play?' => 'Нужна помощь с игрой?',
				'Help & support'                => 'Помощь и поддержка',
				'Need support?'                 => 'Нужна помощь?',
				// Checkout signpost (class-checkout.php), shown above the
				// terms checkbox when a customer is over their spending
				// limit — found still English on the checkout screenshot.
				'Reached your spending limit? Support and advice is available.'
					=> 'Достигли лимита расходов? Поддержка и консультация доступны.',
				// Nera_RP_Services::render_directory() — the "Support
				// organisations" list, found when the standalone section's
				// own Help and support page (templates/standalone/
				// legal-help.php) called straight into this plugin's block
				// render method. The organisations' own names (Citizens
				// Advice, Samaritans…) and one-line blurbs are plain data
				// (get_field()/default_services()), not gettext calls, and
				// stay English either way — a separate, flagged question,
				// not fixed by this filter.
				'Help is available: free, confidential services:'
					=> 'Помощь доступна: бесплатные, конфиденциальные услуги:',
				'Support organisations'        => 'Организации поддержки',
				'No support services are currently listed.'
					=> 'Сейчас нет доступных служб поддержки.',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Translate the sibling nera-complaints-plugin's Complaints page, on
	 * the section's own screens — reached from the new standalone section
	 * page (templates/standalone/legal-complaints.php), which calls
	 * straight into that plugin's own `Nera_CMP_Shortcodes::render_page()`.
	 * Admin-only strings (the Fluent Forms import tool, the admin entries
	 * list table) are out of scope here — `is_admin()` already excludes
	 * them, same as every other map in this file.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_complaints_strings( $translated, $original, $domain ) {
		if ( 'nera-complaints' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'Your rights'      => 'Ваши права',
				'Raising a complaint' => 'Подача жалобы',
				'We take every complaint seriously and aim to resolve it as quickly and fairly as possible. This page explains how to raise a complaint, what happens at each stage, and what to do if you remain dissatisfied after our final response.'
					=> 'Мы серьёзно относимся к каждой жалобе и стремимся разрешить её максимально быстро и справедливо. На этой странице объясняется, как подать жалобу, что происходит на каждом этапе, и что делать, если вас не устроил наш окончательный ответ.',
				'How to raise a complaint' => 'Как подать жалобу',
				'Use the form below, or contact us by email or post using the details in our Terms and Conditions. Every complaint is logged, tracked, and handled by a dedicated member of our team.'
					=> 'Используйте форму ниже или свяжитесь с нами по email или почте, используя данные из наших Условий использования. Каждая жалоба регистрируется, отслеживается и обрабатывается отдельным сотрудником нашей команды.',
				'View Terms and Conditions' => 'Посмотреть Условия использования',
				'What to include'           => 'Что указать',
				'The more detail you provide, the faster we can investigate.'
					=> 'Чем больше деталей вы предоставите, тем быстрее мы сможем провести расследование.',
				'Your full name and contact details (email and phone number).'
					=> 'Ваше полное имя и контактные данные (email и номер телефона).',
				'Your order reference number, if applicable.'
					=> 'Номер вашего заказа, если применимо.',
				'A clear description of what went wrong and when it happened.'
					=> 'Чёткое описание того, что пошло не так и когда это произошло.',
				'Any steps you have already taken to resolve the issue.'
					=> 'Любые шаги, которые вы уже предприняли для решения проблемы.',
				'The outcome you are seeking.' => 'Результат, которого вы добиваетесь.',
				'What happens next'            => 'Что будет дальше',
				'We receive your complaint'    => 'Мы получаем вашу жалобу',
				'Your submission is logged and assigned a reference number.'
					=> 'Ваше обращение регистрируется и получает номер для отслеживания.',
				'We acknowledge it' => 'Мы подтверждаем получение',
				'You receive confirmation with your reference and our target response times.'
					=> 'Вы получаете подтверждение с номером обращения и нашими ориентировочными сроками ответа.',
				'We investigate' => 'Мы проводим расследование',
				'A team member reviews the details and keeps you updated if we need more information.'
					=> 'Сотрудник команды изучает детали и сообщает вам, если нужна дополнительная информация.',
				'We respond' => 'Мы отвечаем',
				'You receive our findings and, where appropriate, the steps we will take.'
					=> 'Вы получаете наши выводы и, при необходимости, информацию о дальнейших шагах.',
				'If your complaint is complex and we need longer to investigate, we will contact you to explain why and give you a revised timescale.'
					=> 'Если ваша жалоба сложная и нам нужно больше времени на расследование, мы свяжемся с вами, объясним причину и сообщим новый срок.',
				'Submit your complaint' => 'Отправить жалобу',
				'Complete all required fields so we can begin an investigation.'
					=> 'Заполните все обязательные поля, чтобы мы могли начать расследование.',
				'If you are still not satisfied' => 'Если вас всё ещё не устроил ответ',
				'After our final response, you may refer your complaint to an independent Alternative Dispute Resolution (ADR) body within 12 months. Using the ADR service is free of charge and does not affect your statutory rights.'
					=> 'После нашего окончательного ответа вы можете в течение 12 месяцев обратиться в независимый орган по разрешению споров (ADR). Услуга ADR бесплатна и не влияет на ваши законные права.',
				'Independent dispute resolution provider' => 'Независимый орган по разрешению споров',
				'Provider' => 'Организация',
				'Website'  => 'Веб-сайт',
				'Email'    => 'Email',
				'Phone'    => 'Телефон',
				'Acknowledgement' => 'Подтверждение',
				// render_timeframes()'s own two SLA grid boxes — second box's
				// own label isn't a separate literal string in that file
				// (built from the same 'Acknowledgement'/response pairing),
				// so only the day/days units need their own entries here.
				'day'  => 'день',
				'days' => 'дней',
				'working day'   => 'рабочий день',
				'working days'  => 'рабочих дней',
				'Full response' => 'Полный ответ',
				'We aim to acknowledge your complaint within %1$d working %2$s and provide a full response within %3$d working %4$s.'
					=> 'Мы стремимся подтвердить получение вашей жалобы в течение %1$d рабочих %2$s и дать полный ответ в течение %3$d рабочих %4$s.',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Russian for the complaints Fluent Form. Its labels and messages are
	 * saved form content, so `gettext` never sees them.
	 *
	 * @return array English => Russian.
	 */
	private static function complaints_form_strings() {
		return array(
			'First Name'                  => 'Имя',
			'Last Name'                   => 'Фамилия',
			'Email Address'               => 'Адрес email',
			'Your email address'          => 'Ваш email',
			'Phone Number'                => 'Номер телефона',
			'Your phone number'           => 'Ваш номер телефона',
			'Order or competition reference' => 'Номер заказа или конкурса',
			'e.g. 12345 or COMP-2026-001' => 'например, 12345 или COMP-2026-001',
			'Enter the order number or competition reference related to your complaint, if applicable.'
				=> 'Укажите номер заказа или конкурса, связанного с жалобой, если применимо.',
			'Complaint Category'          => 'Категория жалобы',
			'Please select the category that best describes your complaint.'
				=> 'Выберите категорию, которая лучше всего описывает вашу жалобу.',
			'- Select a category -'       => '- Выберите категорию -',
			'Payment'                     => 'Оплата',
			'Prize'                       => 'Приз',
			'Conduct'                     => 'Поведение компании',
			'Technical'                   => 'Техническая проблема',
			'Other'                       => 'Другое',
			'Your complaint'              => 'Ваша жалоба',
			'Please describe your complaint in as much detail as possible.'
				=> 'Опишите вашу жалобу как можно подробнее.',
			'Submit Complaint'            => 'Отправить жалобу',
			'This field is required'      => 'Это поле обязательно для заполнения',
			'Email address is required'   => 'Укажите адрес email',
			'Please enter a valid email address' => 'Введите корректный адрес email',
			'Please select a complaint category' => 'Выберите категорию жалобы',
			'Please describe your complaint'     => 'Опишите вашу жалобу',
			'Thank you for your message. We will get in touch with you shortly'
				=> 'Спасибо за ваше сообщение. Мы свяжемся с вами в ближайшее время',
		);
	}

	/**
	 * Whether this is the complaints form being served in Russian.
	 *
	 * @param object $form Fluent Forms form row.
	 * @return bool
	 */
	private static function is_russian_complaints_form( $form ) {
		return 'ru' === self::current()
			&& class_exists( 'Nera_CMP_Settings' )
			&& (int) $form->id === Nera_CMP_Settings::form_id();
	}

	/**
	 * Translate the visible text of the complaints form. Field names and
	 * option values stay English, so stored complaints are unchanged.
	 *
	 * @param object $form Fluent Forms form, fields decoded.
	 * @return object
	 */
	public static function translate_complaints_form( $form ) {
		if ( ! self::is_russian_complaints_form( $form ) || ! is_array( $form->fields ) ) {
			return $form;
		}

		$ru     = self::complaints_form_strings();
		$fields = $form->fields;

		array_walk_recursive(
			$fields,
			static function ( &$value, $key ) use ( $ru ) {
				if ( in_array( $key, array( 'label', 'placeholder', 'help_message', 'message', 'text' ), true ) && is_string( $value ) && isset( $ru[ $value ] ) ) {
					$value = $ru[ $value ];
				}
			}
		);

		$form->fields = $fields;

		return $form;
	}

	/**
	 * Translate the errors the server returns for the complaints form.
	 *
	 * @param array  $validations Rules, then messages.
	 * @param object $form        Fluent Forms form.
	 * @return array
	 */
	public static function translate_complaints_validations( $validations, $form ) {
		if ( ! self::is_russian_complaints_form( $form ) || empty( $validations[1] ) ) {
			return $validations;
		}

		$ru = self::complaints_form_strings();

		foreach ( $validations[1] as $rule => $message ) {
			if ( is_string( $message ) && isset( $ru[ $message ] ) ) {
				$validations[1][ $rule ] = $ru[ $message ];
			}
		}

		return $validations;
	}

	/**
	 * Translate the message shown after the complaints form is sent.
	 *
	 * @param string $message   Confirmation message.
	 * @param int    $insert_id Submission ID.
	 * @param array  $data      Submitted data.
	 * @param object $form      Fluent Forms form.
	 * @return string
	 */
	public static function translate_complaints_confirmation( $message, $insert_id, $data, $form ) {
		if ( ! self::is_russian_complaints_form( $form ) ) {
			return $message;
		}

		$ru = self::complaints_form_strings();

		return isset( $ru[ $message ] ) ? $ru[ $message ] : $message;
	}

	/**
	 * Translate the sibling nera-voluntary-code-plugin's "Our commitment to
	 * player protection" page, on the section's own screens — reached from
	 * the new standalone section page
	 * (templates/standalone/legal-player-protection.php), which calls
	 * straight into that plugin's own `Nera_VC_Page::render_block()`.
	 *
	 * The intro paragraph and every measure's own title/body (Age
	 * verification, Spending limits…) are plain data
	 * (Nera_VC_Settings::intro_copy()/Nera_VC_Content::default_protections())
	 * stored as HTML, not gettext calls — they stay English either way; a
	 * separate, flagged question, not fixed by this filter.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_player_protection_strings( $translated, $original, $domain ) {
		if ( 'nera-voluntary-code-plugin' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'Player protections'           => 'Защита игроков',
				'Transparency'                 => 'Прозрачность',
				'Accountability'                => 'Подотчётность',
				'Read the full Code on GOV.UK' => 'Полный текст Кодекса на GOV.UK',
				'Read our complaints procedure' => 'Наша процедура рассмотрения жалоб',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Translate the sibling woo-wallet plugin's My Wallet panel on the
	 * my-account page, on the section's own screens. Reported by the user
	 * after this session's first pass at the account page (the wallet panel
	 * stayed entirely English despite its own accordion row label already
	 * translating via templates/woocommerce/myaccount/my-account.php's own
	 * hand array) — that array only ever touched the row label, never this
	 * domain's own strings in the panel body.
	 *
	 * Several of the client's supplied Russian values are reused here under
	 * a DIFFERENT English key than the one they were supplied against —
	 * woo-wallet's own copy differs in case/wording from the client's
	 * (`'Total Balance'` here vs the supplied `'Total balance'`, `'Wallet
	 * topup'` vs `'Wallet top-up'`, `'Balance History'` vs `'Balance
	 * history'`) — same Russian word either way, so the translation still
	 * applies; the gettext filter has to match woo-wallet's own exact
	 * source string to ever fire at all. Two strings this plugin's own
	 * code never calls — `'Manage your wallet and transactions
	 * seamlessly.'` (the panel subtitle) and `'For order payment #'` (the
	 * balance-history row prefix) — had no supplied Russian in either
	 * client file either, so both get this plugin's own translation
	 * rather than staying English, per the broader self-translate pass.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_wallet_strings( $translated, $original, $domain ) {
		if ( 'woo-wallet' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'My Wallet'      => 'Мой кошелёк',
				'Pay with wallet.' => 'Оплатить из кошелька.',
				'Total Balance'  => 'Баланс',
				'Wallet topup'   => 'Пополнить кошелёк',
				'Wallet Topup'   => 'Пополнить кошелёк',
				'Enter amount'   => 'Введите сумму',
				'Add Funds'      => 'Пополнить',
				'No transactions found' => 'Операций пока нет',
				'No transactions available' => 'Операций пока нет',
				'Date'           => 'Дата',
				'Details'        => 'Описание',
				'Transactions'   => 'Операции',
				'Balance History' => 'История баланса',
				'Description'    => 'Описание',
				'Amount'         => 'Сумма',
				'Manage your wallet and transactions seamlessly.' => 'Управляйте своим кошельком и операциями в одном месте.',
				'For order payment #' => 'Оплата заказа №',
				// My Account hub rebuild (client findings #2/#45/#46) — found
				// while testing the new "Account details" composite: woo-
				// wallet's own woo_wallet_menu_items() filter re-labels
				// 'edit-account' and 'customer-logout' under ITS OWN domain
				// ('woo-wallet', not 'woocommerce'), replacing WC core's
				// already-translated label with this untranslated one. The
				// old my-account.php sidestepped this with its own hand-
				// translated nav array instead of leaning on gettext for the
				// nav row text; the new hub/composite has no such override,
				// so the gap needs covering here instead.
				'Account details' => 'Данные аккаунта',
				'Logout'           => 'Выйти',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Serve this plugin's own copy of woo-wallet's `wc-endpoint-wallet.php`
	 * (`templates/woo-wallet/wc-endpoint-wallet.php`) for a Russian request,
	 * via that plugin's own `woo_wallet_locate_template` filter — the same
	 * technique `Nera_SAW_Standalone_Chrome::unoverride_template()` already
	 * uses for WooCommerce's own `woocommerce_locate_template` filter.
	 *
	 * The one thing that copy changes is why this exists at all: a wallet
	 * transaction's description (`$transaction->details`) is written to
	 * woo-wallet's own database table once, when the transaction happens
	 * (`class-woo-wallet-wallet.php`'s `debit()`/`credit()`), and this
	 * template prints that stored value with no filter of its own in
	 * between — `self::translate_wallet_strings()` above can translate the
	 * live `__( 'For order payment #', 'woo-wallet' )` call at the moment a
	 * NEW transaction is created, but an OLDER row, already saved in
	 * English before that filter existed (or saved while a player's request
	 * was English), has nothing left to translate by the time it is read
	 * back — found exactly this way, from a screenshot of an existing
	 * balance-history row still reading "For order payment #31438" after
	 * everything else on that screen had already switched to Russian.
	 *
	 * @param string $template      Path woo-wallet resolved.
	 * @param string $template_name Relative template name.
	 * @param string $template_path Template subdirectory woo-wallet was given.
	 * @param string $default_path  Fallback path woo-wallet was given.
	 * @return string
	 */
	public static function override_wallet_template( $template, $template_name, $template_path, $default_path ) {
		unset( $template_path, $default_path );
		if ( 'wc-endpoint-wallet.php' !== $template_name || is_admin() || 'ru' !== self::current() ) {
			return $template;
		}

		$ours = NERA_SAW_PLUGIN_DIR . 'templates/woo-wallet/' . $template_name;

		return file_exists( $ours ) ? $ours : $template;
	}

	/**
	 * Translate an already-stored wallet transaction description on the way
	 * out — see `self::override_wallet_template()`'s docblock for why this
	 * cannot be done any earlier. Only the one known prefix this plugin's
	 * own sibling-plugin integration ever produces is recognised; anything
	 * else (a manual adjustment, a different add-on's own wallet credit)
	 * passes through unchanged, same caution as every map in this file.
	 *
	 * Public rather than this file's usual `protected`/private pattern:
	 * called directly from `templates/woo-wallet/wc-endpoint-wallet.php`,
	 * outside this class.
	 *
	 * @param string $details Stored transaction description.
	 * @return string
	 */
	public static function translate_wallet_transaction_details( $details ) {
		if ( 'ru' !== self::current() ) {
			return $details;
		}

		$prefix = 'For order payment #';
		if ( 0 === strpos( (string) $details, $prefix ) ) {
			return 'Оплата заказа №' . substr( (string) $details, strlen( $prefix ) );
		}

		return $details;
	}

	/**
	 * Translate a standalone page's own `post_title` (the H1 `screen-head.php`
	 * renders via `get_the_title()`), for the 5 new legal/help child pages only.
	 *
	 * `post_title` is written once, in English, when `Nera_SAW_Standalone_Pages
	 * ::ensure()` first creates the page — always in an `is_admin()` context,
	 * where the registry's own `__( 'Terms and Conditions', 'nera-strikeawin' )`
	 * call never actually returns Russian (every gettext translator in this file
	 * is `is_admin()`-gated). So the stored title is permanently English and
	 * `get_the_title()` would echo it unchanged on every later request — this
	 * is the one title-level filter in the whole file, scoped tightly by
	 * `$post_id` so it cannot relabel an unrelated post's title rendered
	 * incidentally on the same screen (e.g. a "recent posts" widget).
	 *
	 * @param string $title   Title WordPress would otherwise return.
	 * @param int    $post_id Post the title belongs to.
	 * @return string
	 */
	public static function translate_standalone_page_titles( $title, $post_id = 0 ) {
		if ( is_admin() || 'ru' !== self::current() ) {
			return $title;
		}
		if ( ! class_exists( 'Nera_SAW_Router' ) || ! Nera_SAW_Router::is_standalone_screen() ) {
			return $title;
		}
		if ( (int) $post_id !== (int) get_queried_object_id() ) {
			return $title;
		}

		$ru = self::saw_ru_strings();

		return isset( $ru[ $title ] ) ? $ru[ $title ] : $title;
	}

	/**
	 * Translate this plugin's OWN fixed UI vocabulary — the catalogue card, the
	 * competition detail page, before‑you‑pay, and the quiz run app's own string
	 * table (`Nera_SAW_Frontend`'s `wp_localize_script( …, 'strings' => […] )`,
	 * read by `src/App.vue`'s `t()`/`fmt()` helpers) — to Russian.
	 *
	 * All of it calls `__()`/`_n()` with this plugin's own `nera-strikeawin`
	 * domain directly, the same way the age‑gate dialog's strings did before that
	 * one got the same treatment: never wired through the shell()/seeder system
	 * the rest of a page like competition.php uses for its admin‑editable copy,
	 * so `saw_lang=ru` had no effect on any of it. Deliberately does NOT cover
	 * the difficulty‑band names (Easy/Moderate/Hard/…) or the tier names
	 * (Standard/Premium) — those are admin‑editable labels (`class-constants.php`,
	 * a competition's own tier config), not this plugin's fixed chrome. Level
	 * names carry their own Russian label (`label_ru`, Ladder screen), read by
	 * `self::translate_level_label()`.
	 *
	 * `is_admin()` excludes this plugin's OWN admin screens, several of which
	 * reuse plain English words from this same list (`Day`, `Month`, `Closes`,
	 * `Sold out`…) for their own admin-facing UI, which must keep following the
	 * admin's own WordPress locale rather than a front-end player's language
	 * toggle.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_saw_strings( $translated, $original, $domain ) {
		if ( 'nera-strikeawin' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}

		$ru = self::saw_ru_strings();

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * The date cell of the account orders list. Hooking the column replaces WooCommerce's
	 * own cell in every language, so English prints the same markup and format it would.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function order_date_column( $order ) {
		$date = $order instanceof WC_Order ? $order->get_date_created() : null;
		if ( ! $date ) {
			return;
		}

		$label = 'ru' === self::current()
			? Nera_SAW_Date::format_ru( $date->getTimestamp(), false )
			: wc_format_datetime( $date );

		printf( '<time datetime="%s">%s</time>', esc_attr( $date->date( 'c' ) ), esc_html( $label ) );
	}

	/**
	 * The sentence at the top of an order: "Order #39032 was placed on October 14, 2026
	 * and is currently On hold."
	 *
	 * Only the status was Russian. The sentence itself is one translatable string with
	 * three markup-wrapped values, and the date is formatted by WordPress in the site's
	 * locale rather than the section's language, so it stayed "October 14, 2026". Rebuilt
	 * whole here in Russian, the date in the section's own Russian form.
	 *
	 * @param string   $sentence The English sentence WooCommerce built.
	 * @param WC_Order $order    Order.
	 * @return string
	 */
	public static function translate_order_status_sentence( $sentence, $order ) {
		if ( is_admin() || 'ru' !== self::current() || ! $order instanceof WC_Order || ! self::is_account_screen() ) {
			return $sentence;
		}

		$created = $order->get_date_created();
		$date    = $created ? Nera_SAW_Date::format_ru( $created->getTimestamp(), false ) : '';

		return sprintf(
			/* translators: 1: order number 2: order date 3: order status (already translated) */
			'Заказ №%1$s оформлен %2$s, текущий статус: %3$s.',
			'<mark class="order-number">' . $order->get_order_number() . '</mark>',
			'<mark class="order-date">' . $date . '</mark>',
			'<mark class="order-status">' . wc_get_order_status_name( $order->get_status() ) . '</mark>'
		);
	}

	/**
	 * Translate the WooCommerce-domain strings on the standalone Login/Register
	 * screen (`templates/woocommerce/myaccount/form-login.php` — the restored
	 * stock template plus this site's own three register fields).
	 *
	 * A `'woocommerce' === $domain` check alone would hijack every WooCommerce
	 * string on the whole install the moment a request's language happens to be
	 * Russian — cart, checkout, the theme's own account page, anywhere the core
	 * templates run — none of which this plugin owns or has any business
	 * relabelling. `Nera_SAW_Router::is_standalone_screen()` is the same guard
	 * `class-router.php` uses to decide whether this section's own assets load
	 * at all, so this filter only ever fires on the section's own screens,
	 * exactly where that template is the one actually rendering.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_loginreg_strings( $translated, $original, $domain ) {
		if ( 'woocommerce' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'Login'                            => 'Вход',
				'Register'                         => 'Регистрация',
				'Required'                         => 'Обязательно',
				'Username or email address'       => 'Имя пользователя или email',
				'Username'                          => 'Имя пользователя',
				'Password'                          => 'Пароль',
				'Remember me'                       => 'Запомнить меня',
				'Log in'                            => 'Войти',
				'Lost your password?'              => 'Забыли пароль?',
				'Full Name'                         => 'Полное имя',
				'Email address'                     => 'Адрес электронной почты',
				'A link to set a new password will be sent to your email address.'
					=> 'Ссылка для установки нового пароля будет отправлена на ваш email.',
				'I agree to the %s'                => 'Принимаю %s',
				// Checkout's own terms-and-conditions sentence — a different
				// wrapper than registration's "I agree to the %s" above,
				// found still English on the real checkout page.
				'I have read and agree to the website %s' => 'Я прочитал(а) и принимаю %s сайта',
				'Terms &amp; Conditions'           => 'Условия использования',
				'I am over the age of 18'         => 'Мне есть 18 лет',
				'privacy policy'                   => 'политика конфиденциальности',
				'terms and conditions'             => 'условия использования',
				/*
				 * Client findings #27/#28: the my-account page's own nav row
				 * labels already translate (templates/woocommerce/myaccount/
				 * my-account.php's own hand-translated array), but every panel
				 * body fired via woocommerce_account_{endpoint}_endpoint, and
				 * the checkout/order-received page, are stock WooCommerce core
				 * templates this plugin cannot edit — gettext is the only hook
				 * available for them, same as the rest of this array. Added
				 * from languages/ru/02-russian-strings-prototype.json and
				 * 02b-russian-strings-dev-build.json (confirmed exact matches
				 * only — see this session's cross-check report for what is
				 * NOT yet covered, e.g. "Actions", billing address fields,
				 * shipping, coupons).
				 */
				'My account'                        => 'Мой аккаунт',
				'Order details'                     => 'Детали заказа',
				'Orders'                             => 'Заказы',
				'Payment method'                     => 'Способ оплаты',
				'First name'                         => 'Имя',
				'Last name'                          => 'Фамилия',
				'Place order'                        => 'Оплатить',
				'Billing details'                    => 'Платёжные данные',
				'Your order'                         => 'Ваш заказ',
				'Date'                                => 'Дата',
				'Total'                               => 'Итого',
				'Email'                               => 'Эл. почта',
				'Order number'                       => 'Номер заказа',
				'Subtotal'                            => 'Промежуточный итог',
				// Addresses panel body (templates/woocommerce/myaccount/my-
				// address.php, stock core) — "Billing address" is the one
				// row-title string with a supplied Russian equivalent; the
				// rest of this block ("Shipping address", the "Edit %s"/
				// "Add %s" wrapper and the empty-state copy) has none in
				// either client file, so it gets this plugin's own
				// translation instead, per the broader self-translate pass.
				'Billing address'                    => 'Платёжный адрес',
				// Edit-account form (templates/myaccount/form-edit-account.php,
				// stock core) — found still English in the broader
				// self-translate pass (screenshot: "Password change" etc.).
				'Display name'                        => 'Отображаемое имя',
				'This will be how your name will be displayed in the account section and in reviews'
					=> 'Так ваше имя будет отображаться в разделе аккаунта и в отзывах',
				'Password change'                     => 'Смена пароля',
				'Current password (leave blank to leave unchanged)'
					=> 'Текущий пароль (оставьте пустым, если не хотите менять)',
				'New password (leave blank to leave unchanged)'
					=> 'Новый пароль (оставьте пустым, если не хотите менять)',
				'Confirm new password'                => 'Подтвердите новый пароль',
				'Save changes'                        => 'Сохранить изменения',
				'Shipping address'                   => 'Адрес доставки',
				'The following addresses will be used on the checkout page by default.'
					=> 'Эти адреса будут использоваться по умолчанию на странице оформления заказа.',
				'Edit %s'                             => 'Изменить %s',
				'Add %s'                              => 'Добавить %s',
				'You have not set up this type of address yet.'
					=> 'Вы ещё не указали адрес этого типа.',
				// Payment methods panel body (templates/woocommerce/myaccount/
				// payment-methods.php, form-add-payment-method.php) — same
				// situation: no supplied Russian in either client file.
				'No saved methods found.'             => 'Сохранённые способы оплаты не найдены.',
				'Add payment method'                  => 'Добавить способ оплаты',
				// Orders table (templates/woocommerce/myaccount/orders.php) —
				// column headings. "Date" and "Total" already have entries
				// above; the rest did not.
				'Order'                                => 'Заказ',
				'Status'                               => 'Статус',
				'Actions'                              => 'Действия',
				'View'                                 => 'Просмотр',
				// My Account nav row (wc_get_account_menu_items(), domain
				// 'woocommerce') — found untranslated during the broader
				// self-translate pass. "Log out" is rendered as a theme-
				// filtered "Logout" on this site's actual nav markup, which
				// never passes through gettext again after that filter runs,
				// so this entry is kept for correctness but will not show on
				// that one row — a theme-level gap this plugin cannot reach.
				'Dashboard'                            => 'Панель управления',
				'Payment methods'                      => 'Способы оплаты',
				'Account details'                       => 'Данные аккаунта',
				'Log out'                               => 'Выйти',
				// Theme's own order/address card templates (woocommerce/myaccount/
				// orders.php, view-order.php, my-address.php, form-edit-address.php
				// — found during the broader self-translate pass, after the
				// edit-account screenshot prompted a full sweep of this theme's
				// other My Account templates for the same class of gap).
				'Addresses'                             => 'Адреса',
				'Order #%1$s'                           => 'Заказ №%1$s',
				'Placed on %1$s'                        => 'Оформлен %1$s',
				'Pay'                                    => 'Оплатить',
				'Pay now'                                => 'Оплатить сейчас',
				'Previous'                               => 'Назад',
				'Next'                                   => 'Далее',
				'Order items'                            => 'Товары заказа',
				'Quantity:'                              => 'Количество:',
				'Order updates'                          => 'Обновления заказа',
				'Phone:'                                 => 'Телефон:',
				'Email:'                                 => 'Эл. почта:',
				'N/A'                                    => 'Не указано',
				'Subtotal:'                              => 'Промежуточный итог:',
				'Discount:'                              => 'Скидка:',
				'Shipping:'                               => 'Доставка:',
				'Total:'                                 => 'Итого:',
				'Save address'                           => 'Сохранить адрес',
				// Checkout billing/address fields (WC_Countries' own default
				// and GB-locale field labels) and the order-notes field — found
				// during the checkout screenshot's own full sweep, the same
				// kind of gap as the My Account templates above: this plugin's
				// 'woocommerce'-domain map reached "Place order"/"Billing
				// address"/etc. already, but never these.
				'Country / Region'                      => 'Страна',
				// Order review heading and the countries the section sells to
				// (values from WooCommerce's own ru_RU pack).
				'Product'                               => 'Товар',
				'United Kingdom (UK)'                   => 'Великобритания',
				'Ireland'                               => 'Ирландия',
				'United Arab Emirates'                  => 'Объединённые Арабские Эмираты',
				'Austria'                               => 'Австрия',
				'Azerbaijan'                            => 'Азербайджан',
				'Belgium'                               => 'Бельгия',
				'Bulgaria'                              => 'Болгария',
				'Bahrain'                               => 'Бахрейн',
				'Cyprus'                                => 'Кипр',
				'Czech Republic'                        => 'Чешская Республика',
				'Denmark'                               => 'Дания',
				'Estonia'                               => 'Эстония',
				'Spain'                                 => 'Испания',
				'Finland'                               => 'Финляндия',
				'France'                                => 'Франция',
				'Greece'                                => 'Греция',
				'Croatia'                               => 'Хорватия',
				'Hungary'                               => 'Венгрия',
				'Iceland'                               => 'Исландия',
				'Italy'                                 => 'Италия',
				'Kuwait'                                => 'Кувейт',
				'Kazakhstan'                            => 'Казахстан',
				'Liechtenstein'                         => 'Лихтенштейн',
				'Lithuania'                             => 'Литва',
				'Luxembourg'                            => 'Люксембург',
				'Latvia'                                => 'Латвия',
				'Malta'                                 => 'Мальта',
				'Netherlands'                           => 'Нидерланды',
				'Norway'                                => 'Норвегия',
				'Oman'                                  => 'Оман',
				'Poland'                                => 'Польша',
				'Portugal'                              => 'Португалия',
				'Qatar'                                 => 'Катар',
				'Romania'                               => 'Румыния',
				'Saudi Arabia'                          => 'Саудовская Аравия',
				'Sweden'                                => 'Швеция',
				'Slovenia'                              => 'Словения',
				'Slovakia'                              => 'Словакия',
				'Türkiye'                               => 'Турция',
				'Street address'                        => 'Адрес',
				// NOT "Apartment, suite, unit, etc." (no "(optional)") — the
				// theme's own nera_customize_default_address_fields() (inc/
				// woocommerce.php) overwrites that field's LABEL with its own
				// __( …, 'nera-competitions' ) call, a different domain; see
				// self::translate_theme_checkout_strings()'s own map. Only
				// the PLACEHOLDER (this field, unchanged by that override)
				// still comes from core under 'woocommerce'.
				'Apartment, suite, unit, etc. (optional)' => 'Квартира, офис и т.д. (необязательно)',
				'Town / City'                            => 'Город',
				'County'                                 => 'Регион',
				'Postcode'                               => 'Почтовый индекс',
				'Phone'                                  => 'Телефон',
				'optional'                               => 'необязательно',
				'Order notes'                            => 'Комментарий к заказу',
				'Notes about your order, e.g. special notes for delivery.'
					=> 'Комментарий к заказу, например особые пожелания по доставке.',
				// order-received.php (theme's own copy of this core template).
				'Thank you. Your order has been received.' => 'Спасибо. Ваш заказ получен.',
				// checkout/form-coupon.php (core — the theme's own coupon
				// partial is not what actually renders on checkout; found
				// still English on the checkout screenshot).
				'Have a coupon?'                 => 'Есть промокод?',
				'Click here to enter your code'  => 'Нажмите, чтобы ввести его',
				'Coupon code'                     => 'Код купона',
				'Apply coupon'                    => 'Применить купон',
				'Coupon:'                         => 'Купон:',
				// checkout/form-shipping.php's own "Additional information"
				// heading (lowercase i — a different string than the theme's
				// own "Additional Information", found still English
				// alongside the coupon form on the same screenshot).
				'Additional information'          => 'Дополнительная информация',
				// Theme's own tabbed login/register form (woocommerce/
				// myaccount/form-login.php) and page.php's eyebrow label —
				// found during the follow-up sweep of the 192 supplied-JSON
				// keys. Distinct from entries already above: different
				// capitalisation/punctuation at these exact call sites.
				'Confirm Password'                => 'Подтвердите пароль',
				'Enter your username or email'    => 'Введите имя пользователя или email',
				'Enter your password'              => 'Введите пароль',
				'Enter your full name'             => 'Введите полное имя',
				'Welcome Back'                      => 'С возвращением',
				'Join us and start entering competitions today' => 'Присоединяйтесь и начните участвовать в конкурсах сегодня',
				'Log in to your account to continue' => 'Войдите в аккаунт, чтобы продолжить',
				'Your Account'                      => 'Ваш аккаунт',
				'Create Account'                    => 'Создать аккаунт',
				'No order has been made yet.'       => 'Заказов пока нет.',
				'Browse products'                   => 'Смотреть конкурсы',
				'Show password'                     => 'Показать пароль',
				'Hide password'                     => 'Скрыть пароль',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * The registration screen's privacy-policy paragraph — the one string on
	 * this page `translate_loginreg_strings()` above cannot reach. WooCommerce
	 * builds it with `get_option( 'woocommerce_registration_privacy_policy_text',
	 * $default )`, and this site (like most) has that option saved with a real
	 * value already, so `get_option()` returns the stored row and the `__()`
	 * call building the fallback default never even runs — there is no
	 * `gettext` call here to filter. `woocommerce_get_privacy_policy_text` is
	 * the one filter WooCommerce still passes the resolved text through
	 * regardless of which branch produced it (see `wc_get_privacy_policy_text()`
	 * in wc-template-functions.php), which is why this hooks that one instead.
	 * The `[privacy_policy]` placeholder is left intact — `wc_replace_policy_
	 * page_link_placeholders()` swaps it for the actual link afterwards, and
	 * that link's own text ("privacy policy") is a plain `__()` call already
	 * covered by the map above.
	 *
	 * @param string $text Text WordPress would otherwise return.
	 * @param string $type Which policy text this is ('checkout' or 'registration').
	 * @return string
	 */
	public static function translate_privacy_policy_text( $text, $type ) {
		if ( ! in_array( $type, array( 'registration', 'checkout' ), true ) || is_admin() || 'ru' !== self::current() ) {
			return $text;
		}
		if ( ! self::is_account_screen() ) {
			return $text;
		}

		if ( 'checkout' === $type ) {
			// Same stored-option gap as registration's own text below, found
			// on the checkout screenshot: woocommerce_checkout_privacy_policy_
			// text is saved in this site's DB with the stock English default,
			// so the __() call building that default never runs either.
			return 'Ваши персональные данные будут использованы для обработки вашего заказа, обеспечения работы сайта, а также для других целей, описанных в нашей [privacy_policy].';
		}

		return 'Ваши персональные данные будут использованы для улучшения вашего опыта на этом сайте, управления доступом к вашему аккаунту, а также для других целей, описанных в нашей [privacy_policy].';
	}

	/**
	 * WooCommerce's order-status labels (`wc-order-functions.php`,
	 * `class-wc-post-types.php`) — the Orders table's own "Status" column and
	 * the order-details page both print one of these. Every one of them is a
	 * `_x( $label, 'Order status', 'woocommerce' )` call, which WordPress
	 * routes through `gettext_with_context` rather than plain `gettext` — a
	 * second, separate filter hook, which is why none of this ever matched
	 * `translate_loginreg_strings()` above despite sharing its domain. No
	 * supplied Russian in either client file, so this is this plugin's own
	 * translation, per the broader self-translate pass.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $text       Original (English) string.
	 * @param string $context    Disambiguating context WordPress was given.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_order_status_labels( $translated, $text, $context, $domain ) {
		if ( 'woocommerce' !== $domain || 'Order status' !== $context || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'Pending payment' => 'Ожидает оплаты',
				'Processing'      => 'В обработке',
				'On hold'         => 'Отложен',
				'Completed'       => 'Выполнен',
				'Cancelled'       => 'Отменён',
				'Refunded'        => 'Возвращён',
				'Failed'          => 'Не выполнен',
				'Draft'           => 'Черновик',
			);
		}

		return isset( $ru[ $text ] ) ? $ru[ $text ] : $translated;
	}

	/**
	 * Translate a payment gateway's own title, as shown in the checkout
	 * payment-method list — `$gateway->get_title()`, resolved from whatever
	 * the admin saved in that gateway's settings (`WC_Payment_Gateway::
	 * $title`, a stored option), not a fresh `__()` call this plugin's own
	 * `gettext` filters could otherwise reach. `woocommerce_gateway_title`
	 * is WooCommerce's own filter for exactly this — the same one the
	 * active theme already hooks, at the default priority, to append a
	 * "Sufficient Balance" badge onto the wallet gateway's title
	 * (`inc/woocommerce.php`'s `nera_customize_wallet_gateway_title()`) —
	 * this runs at priority 5, BEFORE that badge is appended, so the badge
	 * text itself (a plain `esc_html_e( …, 'nera-competitions' )` call,
	 * already covered by `self::translate_theme_checkout_strings()`) still
	 * translates on its own, on top of this filter's own result, rather
	 * than this map needing to match the combined title+badge HTML.
	 *
	 * Matched by `$gateway_id` AND the exact known English title, not title
	 * alone — an admin free to rename a gateway's title to anything should
	 * see exactly what they typed, not a translation keyed to words they
	 * may have since changed.
	 *
	 * @param string $title      Gateway title WooCommerce would otherwise return.
	 * @param string $gateway_id Gateway ID.
	 * @return string
	 */
	public static function translate_gateway_titles( $title, $gateway_id ) {
		if ( is_admin() || 'ru' !== self::current() || ! self::is_account_screen() ) {
			return $title;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				'wallet'           => array( 'Wallet payment' => 'Оплата кошельком' ),
				'cashflows_card'   => array( 'Pay with Apple / Google Pay ( Debit & Credit )' => 'Apple / Google Pay (дебетовая и кредитная карта)' ),
				'nera_wallet_split' => array( 'Part wallet, part card' => 'Частично кошелёк, частично карта' ),
			);
		}

		return isset( $ru[ $gateway_id ][ $title ] ) ? $ru[ $gateway_id ][ $title ] : $title;
	}

	/**
	 * The Orders table's item-count cell (`templates/myaccount/orders.php`):
	 * `sprintf( _n( '%1$s for %2$s item', '%1$s for %2$s items', $count,
	 * 'woocommerce' ), $total, $count )`. English only ever chooses between
	 * its own two forms; Russian needs three (один товар / два товара / пять
	 * товаров), the same mismatch `Nera_SAW_I18n::n()` exists to fix for this
	 * plugin's own strings — but that class is deliberately scoped to this
	 * plugin's own `nera-strikeawin` domain (see its docblock), so a stock
	 * WooCommerce template needs its own `ngettext` handling rather than
	 * reusing it. `self::ru_plural_form()` is the same one/few/many rule,
	 * kept as a small private duplicate here rather than reaching into that
	 * class's own (deliberately protected) implementation.
	 *
	 * Also covers `wc_get_account_menu_items()`'s own "Addresses" nav label —
	 * `_n( 'Address', 'Addresses', $count, 'woocommerce' )`, the one nav-row
	 * label built with a real plural rather than a fixed string, so it could
	 * never live in `translate_loginreg_strings()`'s plain map either. Found
	 * alongside the item-count plural, same domain, same filter, so handled
	 * here rather than opening a third `ngettext` method for one more string.
	 *
	 * Only the two known `$single` values are ever translated; anything else
	 * (a core update adding a new plural string to this domain) falls
	 * through to `$translated` unchanged, same as every other filter in this
	 * file.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $single     Singular source string.
	 * @param string $plural     Plural source string.
	 * @param int    $number     The count being formatted for.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_woocommerce_plurals( $translated, $single, $plural, $number, $domain ) {
		unset( $plural );
		if ( 'woocommerce' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		if ( '%1$s for %2$s item' === $single ) {
			return self::ru_plural_form( (int) $number, '%1$s за %2$s товар|%1$s за %2$s товара|%1$s за %2$s товаров' );
		}

		if ( 'Address' === $single ) {
			return 'Addresses' === $translated ? 'Адреса' : 'Адрес';
		}

		return $translated;
	}

	/**
	 * Translate the sibling "Instant Win Rules" plugin's one checkout-facing
	 * string — the "Processing your order…" overlay message shown while a
	 * large-quantity ticket purchase is being submitted. Everything else in
	 * that plugin's domain is an admin update-notice, already excluded by
	 * the `is_admin()` check below. Found still English on the checkout
	 * screenshot during the broader self-translate pass.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_instant_win_threshold_strings( $translated, $original, $domain ) {
		if ( 'nera-instant-win-threshold' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		if ( 'Processing your order&hellip; this can take a moment for large ticket quantities.' === $original ) {
			return 'Обрабатываем ваш заказ&hellip; это может занять некоторое время при большом количестве билетов.';
		}

		return $translated;
	}

	/**
	 * Translate the sibling spending-limit plugin's Account Details card —
	 * heading, fields, status messages and the small AJAX/checkout dialogs —
	 * on the section's own screens. None of it has supplied Russian in
	 * either client file (confirmed: not one of these English strings
	 * matches a key in `languages/ru/02-russian-strings-prototype.json` or
	 * `02b-russian-strings-dev-build.json`), so this is this plugin's own
	 * translation, per the broader self-translate pass. The one genuine
	 * count-driven plural this domain has ("N period(s) configured") is
	 * handled separately, by `self::translate_spending_limit_plurals()`
	 * below — `_n()` never reaches a plain `gettext` filter.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_spending_limit_strings( $translated, $original, $domain ) {
		if ( 'nera-spending-limit' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() && ! self::is_pay_sheet_request() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				// Account Details card.
				'Spending limit'   => 'Лимит расходов',
				'Set a voluntary cap on how much you spend.' => 'Установите добровольное ограничение суммы расходов.',
				'Amount limit'     => 'Сумма лимита',
				'Enter the maximum amount you want to spend in the selected period.'
					=> 'Укажите максимальную сумму, которую вы готовы потратить за выбранный период.',
				'Limit type'       => 'Тип лимита',
				'Custom period'    => 'Произвольный период',
				'Save'             => 'Сохранить',
				'Your spending limit is turned off.' => 'Ваш лимит расходов отключён.',
				'You have not set a spending limit yet.' => 'Вы ещё не установили лимит расходов.',
				'Select one or more periods on the calendar to activate your limit.'
					=> 'Выберите один или несколько периодов в календаре, чтобы активировать лимит.',
				'Your limit is %1$s (%2$s).' => 'Ваш лимит: %1$s (%2$s).',
				'You must be logged in.' => 'Вы должны войти в аккаунт.',
				'Security check failed. Please refresh and try again.'
					=> 'Проверка безопасности не пройдена. Обновите страницу и попробуйте снова.',
				'This feature is not available.' => 'Эта функция недоступна.',
				'Your spending limit has been turned off.' => 'Ваш лимит расходов отключён.',
				'Your spending limit has been removed. Select periods to set a new one.'
					=> 'Ваш лимит расходов удалён. Выберите периоды, чтобы установить новый.',
				'Your spending limit has been saved.' => 'Ваш лимит расходов сохранён.',
				// Limit-type / custom-period dropdown options (class-settings.php) —
				// reach this filter via wp_localize_script's own __() calls; see
				// class-assets.php's docblock note on why that is still reachable.
				'Daily'   => 'Ежедневно',
				'Weekly'  => 'Еженедельно',
				'Monthly' => 'Ежемесячно',
				'Yearly'  => 'Ежегодно',
				'Custom'  => 'Произвольный',
				'Day'     => 'День',
				'Week'    => 'Неделя',
				'Month'   => 'Месяц',
				'Year'    => 'Год',
				'Custom (%s)' => 'Произвольный (%s)',
				// Remove-period dialog, save button states (class-assets.php).
				'Remove this period?' => 'Удалить этот период?',
				'This period will no longer have a spending limit applied.'
					=> 'На этот период больше не будет действовать лимит расходов.',
				'Cancel'   => 'Отмена',
				'Remove'   => 'Удалить',
				'Saving…'  => 'Сохранение…',
				'Something went wrong. Please try again.' => 'Что-то пошло не так. Пожалуйста, попробуйте снова.',
				'Click the calendar to select the periods to limit.'
					=> 'Нажмите на календарь, чтобы выбрать периоды для лимита.',
				// Checkout over-limit dialog (class-assets.php, class-cart.php).
				'You are over your spending limit' => 'Вы превысили лимит расходов',
				'Continue anyway' => 'Всё равно продолжить',
				// Checkout spending-limit card (class-checkout.php).
				'Spending limit (%s)' => 'Лимит расходов (%s)',
				'Your limit'          => 'Ваш лимит',
				'Spent this period'   => 'Потрачено за период',
				'Remaining'           => 'Осталось',
				'This order'          => 'Этот заказ',
				'Wallet balance'      => 'Баланс кошелька',
				'This order exceeds your spending limit and your wallet balance does not cover it. Top up your wallet or reduce the order to continue.'
					=> 'Этот заказ превышает ваш лимит расходов, а баланс кошелька его не покрывает. Пополните кошелёк или уменьшите заказ, чтобы продолжить.',
				'This order will take you over the spending limit you set. You can continue, but you will be asked to confirm.'
					=> 'Этот заказ превысит установленный вами лимит расходов. Вы можете продолжить, но потребуется подтверждение.',
				'This order exceeds your spending limit and your wallet balance does not cover it. Please top up your wallet or reduce your order.'
					=> 'Этот заказ превышает ваш лимит расходов, а баланс кошелька его не покрывает. Пожалуйста, пополните кошелёк или уменьшите заказ.',
				'This order exceeds the spending limit you set. Please confirm you want to continue.'
					=> 'Этот заказ превышает установленный вами лимит расходов. Подтвердите, что хотите продолжить.',
				// Validation errors (class-user-limit.php).
				'Please choose a valid limit type.' => 'Пожалуйста, выберите корректный тип лимита.',
				'Please set an amount of at least 1.' => 'Пожалуйста, укажите сумму не менее 1.',
				'Please choose a valid custom period type.' => 'Пожалуйста, выберите корректный тип произвольного периода.',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Translate the spending-limit plugin's over-limit confirmation message
	 * — an ADMIN-EDITABLE ACF option field (`nera_sl_over_limit_message`),
	 * not a `__()` call at all, so none of this file's `gettext` filters
	 * could ever reach it. `class-checkout.php` reads it via
	 * `Nera_SL_Settings::over_limit_message()`, which falls back to a plain
	 * PHP constant (`DEFAULT_OVER_LIMIT_MESSAGE`) when the field is empty —
	 * found still English on a real confirmation-dialog screenshot despite
	 * the surrounding dialog's title/buttons (`confirmTitle`/`cancel`/
	 * `continue`, already in `self::translate_spending_limit_strings()`'s
	 * own map) rendering correctly in Russian.
	 *
	 * Hooked on ACF's own `acf/load_value/name=…` filter — the field's
	 * name, not its key, so this does not need to know that field's key —
	 * rather than editing that plugin's file. Only replaces the value when
	 * it still reads exactly the stock English default: an admin who wrote
	 * their own message (in English or already in Russian) sees exactly
	 * what they typed, never silently overwritten.
	 *
	 * @param mixed      $value   Field value ACF would otherwise return.
	 * @param int|string $post_id Post/options ID the field belongs to.
	 * @param array      $field   ACF field settings.
	 * @return mixed
	 */
	public static function translate_spending_limit_over_message( $value, $post_id, $field ) {
		unset( $post_id, $field );
		if ( is_admin() || 'ru' !== self::current() ) {
			return $value;
		}
		if ( ! self::is_account_screen() ) {
			return $value;
		}

		$default = 'This order will take you over the spending limit you set. Do you want to continue anyway?';
		if ( $default !== $value ) {
			return $value;
		}

		return 'Этот заказ превысит установленный вами лимит расходов. Хотите продолжить?';
	}

	/**
	 * The Voluntary Code badge in the footer. Its text is a field value (the built-in
	 * default or whatever an editor typed), not a gettext string, so it is translated here
	 * when it is still the default.
	 *
	 * @param mixed      $value   Field value.
	 * @param int|string $post_id Post ID.
	 * @param array      $field   ACF field settings.
	 * @return mixed
	 */
	public static function translate_voluntary_code_footer( $value, $post_id, $field ) {
		unset( $post_id, $field );
		if ( is_admin() || 'ru' !== self::current() || 'We follow the Voluntary Code for Prize Draw Operators' !== $value ) {
			return $value;
		}

		return 'Мы следуем Добровольному кодексу операторов призовых розыгрышей';
	}

	/**
	 * The Voluntary Code plugin's own gettext strings that a player reads.
	 *
	 * @param string $translated Translated text.
	 * @param string $text       Original text.
	 * @param string $domain     Text domain.
	 * @return string
	 */
	public static function translate_voluntary_code_strings( $translated, $text, $domain ) {
		if ( 'nera-voluntary-code-plugin' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		$ru = array(
			'Voluntary Code commitment' => 'Обязательство по Добровольному кодексу',
		);

		return isset( $ru[ $text ] ) ? $ru[ $text ] : $translated;
	}

	/**
	 * A difficulty level's name as a Russian player reads it: the level's own Russian label
	 * from the Ladder screen when set, else the five names the ladder ships with are
	 * translated and any other name is left exactly as written.
	 * Never applied in the admin: the Ladder screen edits and saves the stored English name.
	 *
	 * @param string $label    Level label.
	 * @param string $label_ru The level's Russian label ('' = none).
	 * @return string
	 */
	public static function translate_level_label( $label, $label_ru = '' ) {
		if ( is_admin() || 'ru' !== self::current() ) {
			return $label;
		}
		if ( '' !== trim( (string) $label_ru ) ) {
			return (string) $label_ru;
		}
		static $ru = array(
			'Easy'      => 'Легко',
			'Moderate'  => 'Умеренно',
			'Hard'      => 'Сложно',
			'Very Hard' => 'Очень сложно',
			'Expert'    => 'Эксперт',
		);

		return isset( $ru[ $label ] ) ? $ru[ $label ] : $label;
	}

	/**
	 * The one genuine count-driven plural the spending-limit domain has:
	 * `class-account.php`'s "Your limit is {amount} per selected {period} —
	 * N period(s) configured." sentence. Same reasoning as
	 * `self::translate_woocommerce_plurals()` above — Russian's three forms
	 * packed into one lookup, picked by `self::ru_plural_form()` rather than
	 * the plain two-way map `self::translate_spending_limit_strings()` uses
	 * for everything else in this domain.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $single     Singular source string.
	 * @param string $plural     Plural source string.
	 * @param int    $number     The count being formatted for.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_spending_limit_plurals( $translated, $single, $plural, $number, $domain ) {
		unset( $plural );
		if ( 'nera-spending-limit' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}
		if ( 'Your limit is %1$s per selected %2$s — %3$d period configured.' !== $single ) {
			return $translated;
		}

		return self::ru_plural_form(
			(int) $number,
			'Лимит: %1$s за период «%2$s» — настроен %3$d период.'
				. '|Лимит: %1$s за период «%2$s» — настроено %3$d периода.'
				. '|Лимит: %1$s за период «%2$s» — настроено %3$d периодов.'
		);
	}

	/**
	 * Translate the sibling self-exclusion plugin's "Manage my account" panel
	 * (the pause/suspend/close forms and their status messages) and the
	 * login/entry blocking messages it shows an excluded user. None of it
	 * has supplied Russian in either client file, so this is this plugin's
	 * own translation, per the broader self-translate pass.
	 *
	 * `'CLOSE'` itself — the placeholder and the literal word the close form
	 * asks a player to type — is deliberately NOT in this map.
	 * `class-account.php::handle_request()` and `assets/js/account-status.js`
	 * both check the submitted text against the literal English word `CLOSE`
	 * (case-sensitive, not translatable on their side), so translating the
	 * placeholder would show the player a word that then fails that check.
	 * The surrounding sentence (`'Type CLOSE to confirm:'` etc.) still
	 * translates — with `CLOSE` kept in Latin letters inside the Russian
	 * text — the same convention the client's own files use for `[BRAND]`.
	 *
	 * One known gap this cannot close: the login-block and entry-block
	 * messages (`class-guard.php`) splice a reactivation date in via
	 * `date_i18n()` and plain `sprintf()`, AFTER this filter has already
	 * returned the (translatable) template — the date value itself is
	 * built by `class-guard.php`'s own code, never passed through a
	 * `gettext` call this plugin can intercept, and keeps WordPress's
	 * actual site locale (English) regardless of `saw_lang`.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_self_exclusion_strings( $translated, $original, $domain ) {
		if ( 'nera-self-exclusion' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				// Status labels (class-state.php) — shared by the status panel's
				// own heading and every message below that embeds one.
				'Paused'    => 'Приостановлен',
				'Suspended' => 'Заблокирован',
				'Closed'    => 'Закрыт',
				'Active'    => 'Активен',
				// My Account nav row (class-account.php's own menu-item filter).
				'Manage my account' => 'Управление аккаунтом',
				// MODE A — already-excluded status panel.
				'Account %s' => 'Аккаунт: %s',
				'Your account has been permanently closed. This cannot be reversed.'
					=> 'Ваш аккаунт был закрыт навсегда. Это действие нельзя отменить.',
				'If you believe this was an error, or you need assistance, please contact our support team.'
					=> 'Если вы считаете, что это ошибка, или вам нужна помощь, свяжитесь с нашей службой поддержки.',
				'Your account is %1$s until %2$s.' => 'Ваш аккаунт %1$s до %2$s.',
				'This break cannot be ended early. Your account will reactivate automatically once the period has passed.'
					=> 'Этот перерыв нельзя закончить досрочно. Аккаунт автоматически восстановится по окончании срока.',
				// MODE B — the three forms.
				'Responsible gambling tools' => 'Инструменты ответственной игры',
				'If you want to take a break from competitions, you can pause or suspend your account for a set period, or close it permanently. These tools are here to help you stay in control.'
					=> 'Если вы хотите сделать перерыв в участии в конкурсах, вы можете приостановить или заблокировать аккаунт на определённый срок либо закрыть его навсегда. Эти инструменты помогут вам сохранять контроль.',
				'Take a short break' => 'Сделать короткий перерыв',
				'Pause your account for up to 6 months. It will reactivate automatically.'
					=> 'Приостановите аккаунт на срок до 6 месяцев. Он восстановится автоматически.',
				'How long would you like to pause?' => 'На сколько вы хотите поставить аккаунт на паузу?',
				'1 day'    => '1 день',
				'1 week'   => '1 неделя',
				'1 month'  => '1 месяц',
				'3 months' => '3 месяца',
				'6 months' => '6 месяцев',
				'Or enter a custom number of days (1–183):' => 'Или укажите своё количество дней (от 1 до 183):',
				'e.g. 14' => 'например, 14',
				'Pause my account' => 'Поставить аккаунт на паузу',
				'Longer suspension' => 'Длительная блокировка',
				'Suspend your account for 6 months to 5 years. It will reactivate automatically.'
					=> 'Заблокируйте аккаунт на срок от 6 месяцев до 5 лет. Он восстановится автоматически.',
				'How long would you like to suspend?' => 'На какой срок вы хотите заблокировать аккаунт?',
				'1 year'  => '1 год',
				'2 years' => '2 года',
				'5 years' => '5 лет',
				'Suspend my account' => 'Заблокировать аккаунт',
				'Permanently close account' => 'Закрыть аккаунт навсегда',
				'This is irreversible. Once closed, your account cannot be reopened.'
					=> 'Это необратимо. После закрытия аккаунт нельзя будет восстановить.',
				'Warning: this action is permanent and cannot be undone.'
					=> 'Внимание: это действие необратимо, и его нельзя отменить.',
				'Closing your account will immediately log you out and permanently prevent you from logging back in. You will lose access to your competition history and any active entries. Please contact support before proceeding if you have any questions.'
					=> 'Закрытие аккаунта немедленно завершит вашу сессию и навсегда лишит вас возможности войти снова. Вы потеряете доступ к истории конкурсов и всем активным заявкам. Если у вас есть вопросы, свяжитесь со службой поддержки, прежде чем продолжить.',
				'I understand this will permanently close my account and cannot be reversed.'
					=> 'Я понимаю, что это навсегда закроет мой аккаунт и это действие нельзя отменить.',
				'Type CLOSE to confirm:' => 'Введите CLOSE для подтверждения:',
				// JS confirm() dialog (class-assets.php's 'confirmClose').
				'This will permanently close your account and cannot be reversed. Continue?'
					=> 'Это навсегда закроет ваш аккаунт, и действие нельзя будет отменить. Продолжить?',
				'Permanently close my account' => 'Закрыть мой аккаунт навсегда',
				// Server-side validation / flow messages (class-account.php).
				'Security check failed. Please refresh the page and try again.'
					=> 'Проверка безопасности не пройдена. Обновите страницу и попробуйте снова.',
				'Invalid request. Please try again.' => 'Некорректный запрос. Пожалуйста, попробуйте снова.',
				'Please choose a pause duration between 1 and 183 days.'
					=> 'Пожалуйста, выберите длительность паузы от 1 до 183 дней.',
				'Please choose a suspension duration between 6 and 60 months.'
					=> 'Пожалуйста, выберите длительность блокировки от 6 до 60 месяцев.',
				'Please tick the confirmation checkbox and type CLOSE to permanently close your account.'
					=> 'Пожалуйста, отметьте флажок подтверждения и введите CLOSE, чтобы навсегда закрыть аккаунт.',
				'Your account has been permanently closed (%s). You will not be able to log in again. Please contact support if you need help.'
					=> 'Ваш аккаунт был окончательно закрыт (%s). Вы больше не сможете войти. Если вам нужна помощь, свяжитесь со службой поддержки.',
				'Your self-exclusion request has been received (%s). You have been logged out. Your account will reactivate automatically when the period ends.'
					=> 'Ваш запрос на самоисключение получен (%s). Вы вышли из аккаунта. Он автоматически восстановится по окончании срока.',
				// Login-block / entry-block messages (class-guard.php). The
				// reactivation date these splice in via %2$s stays English —
				// see this method's docblock.
				'Your account has been permanently closed and can no longer be used to log in. Please contact support if you need help.'
					=> 'Ваш аккаунт был окончательно закрыт, и вход больше невозможен. Если вам нужна помощь, свяжитесь со службой поддержки.',
				'Your account is currently %1$s until %2$s. It will reactivate automatically, you cannot log in until then. Please contact support if you need help.'
					=> 'Ваш аккаунт сейчас %1$s до %2$s. Он восстановится автоматически, до этого момента вход невозможен. Если вам нужна помощь, свяжитесь со службой поддержки.',
				'Your account is closed, so you cannot enter competitions.'
					=> 'Ваш аккаунт закрыт, поэтому вы не можете участвовать в конкурсах.',
				'Your account is currently %1$s, so you cannot enter competitions. It will reactivate on %2$s.'
					=> 'Ваш аккаунт сейчас %1$s, поэтому вы не можете участвовать в конкурсах. Он восстановится %2$s.',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Translate the active theme's own `nera-competitions-standard`-domain
	 * strings on its My Account templates (`woocommerce/myaccount/
	 * form-edit-account.php`, `form-edit-address.php`, `my-address.php`,
	 * `orders.php`, `dashboard.php`) — found during a full sweep of those
	 * templates prompted by the client's edit-account screenshot. These are
	 * genuine `__()`/`esc_html_e()` calls under the theme's own text domain,
	 * so a plain `gettext` filter reaches them the same way as any sibling
	 * plugin's domain above — no template override needed for these.
	 *
	 * A SEPARATE, larger group of strings on these same templates (dashboard
	 * stat-card labels, "Total Orders"/"Wallet Balance"/etc., the orders
	 * card's "Items:"/"Total:" summary line, "Personal Information"/
	 * "Password change" on edit-account, "Not set"/"Active" on my-address)
	 * are literal English baked directly into the theme's markup, calling no
	 * translation function at all — not reachable by this filter, or by any
	 * filter, without a template override. `self::override_wallet_template()`
	 * is one example of that approach, applied so far only to woo-wallet's
	 * single most-reported string; the much longer list of theme-hardcoded
	 * strings this sweep turned up has not been overridden the same way
	 * pending the user's own call on taking on that many template copies —
	 * see this session's own report for the full list.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_theme_account_strings( $translated, $original, $domain ) {
		if ( 'nera-competitions-standard' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				// form-edit-account.php.
				'Back to Dashboard' => 'Назад на панель управления',
				'Update your account information and password' => 'Обновите данные аккаунта и пароль',
				'Leave blank to keep your current password' => 'Оставьте пустым, если не хотите менять пароль',
				'Deactivate account' => 'Деактивировать аккаунт',
				'Permanently delete your account and personal data associated with it. This cannot be undone.'
					=> 'Безвозвратно удалить ваш аккаунт и связанные с ним персональные данные. Это действие нельзя отменить.',
				'Deactivate Account' => 'Деактивировать аккаунт',
				'Delete your account?' => 'Удалить аккаунт?',
				'This will permanently remove your account. If you are sure, click Yes.'
					=> 'Это безвозвратно удалит ваш аккаунт. Если вы уверены, нажмите «Да».',
				'Cancel' => 'Отмена',
				'Yes' => 'Да',
				// form-edit-address.php.
				'Back to addresses' => 'Назад к адресам',
				'Update your address information' => 'Обновите информацию об адресе',
				// my-address.php.
				'Manage your billing and shipping addresses' => 'Управляйте адресами для выставления счетов и доставки',
				'Add your address for faster checkout' => 'Добавьте адрес для быстрого оформления заказа',
				'Address Information' => 'Информация об адресе',
				'These addresses will be pre-filled during checkout. Make sure they are accurate to ensure smooth delivery of your prizes.'
					=> 'Эти адреса будут автоматически подставляться при оформлении заказа. Убедитесь, что они указаны верно, чтобы призы были доставлены без задержек.',
				// orders.php.
				'View and manage your competition orders' => 'Просматривайте и управляйте заказами по конкурсам',
				'Tickets' => 'Билеты',
				// Not a real count-driven plural on this call site (a plain
				// esc_html__(), not _n() — no count reaches this filter), so
				// this is the "many" Russian form only, same approximation
				// `Nera_SAW_I18n` exists to avoid elsewhere but cannot here
				// without this theme's own call site switching to _n().
				'+%d more' => 'ещё +%d',
				'Orders list pages' => 'Страницы списка заказов',
				'+%d more tickets' => 'ещё +%d билетов',
				// dashboard.php.
				'Ready to win big? Check out our latest competitions!' => 'Готовы выиграть по-крупному? Загляните в наши последние конкурсы!',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * Translate the active theme's own `nera-competitions`-domain strings on
	 * its checkout templates (`woocommerce/checkout/form-checkout.php`,
	 * `form-coupon.php`, and the `template-parts/checkout/*.php` partials it
	 * assembles — billing details, order review, payment section, the
	 * wallet balance/partial-payment panels). A SEPARATE domain from
	 * `self::translate_theme_account_strings()`'s own `nera-competitions-
	 * standard` — this theme gives its My Account templates and its
	 * checkout templates two different text domains — found only once the
	 * checkout screenshot made clear the My Account sweep's own filter
	 * never had a chance of reaching these.
	 *
	 * Also the theme's own `%d item(s) in your order` cart-count line, which
	 * `self::translate_theme_checkout_plurals()` below handles (a real
	 * `_n()` call, not reachable from a plain `gettext` filter).
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $original   Original (English) string.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_theme_checkout_strings( $translated, $original, $domain ) {
		if ( 'nera-competitions' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				// form-checkout.php / thankyou.php (progress steps, shared).
				'Cart'     => 'Корзина',
				'Checkout' => 'Оформление',
				'Complete' => 'Готово',
				'Sign in to complete your order' => 'Войдите, чтобы завершить заказ',
				'Please log in to your account or create a new one to proceed to checkout.'
					=> 'Пожалуйста, войдите в аккаунт или создайте новый, чтобы перейти к оформлению заказа.',
				'Log In'         => 'Войти',
				'Create Account' => 'Создать аккаунт',
				'Your order has been successfully placed.' => 'Ваш заказ успешно оформлен.',
				// billing-details.php.
				'Billing Details'        => 'Платёжные данные',
				'Shipping Details'       => 'Данные доставки',
				'Additional Information' => 'Дополнительная информация',
				// inc/woocommerce.php's nera_customize_default_address_fields()
				// — overwrites address_2's core 'woocommerce'-domain label
				// with this domain instead (found via this field staying
				// English despite self::translate_loginreg_strings() already
				// having an entry for the 'woocommerce' version).
				'Apartment, suite, unit, etc.' => 'Квартира, офис и т.д.',
				// order-review.php.
				'Order Summary'      => 'Сводка заказа',
				'Draw: %s'           => 'Розыгрыш: %s',
				'Wallet partial payment' => 'Частичная оплата кошельком',
				'%1$s will be debited from your wallet and %2$s will be paid through another payment method.'
					=> '%1$s будет списано с вашего кошелька, а %2$s будет оплачено другим способом.',
				'Use %1$s from wallet, pay %2$s with another method.'
					=> 'Использовать %1$s с кошелька, оплатить %2$s другим способом.',
				'Subtotal'             => 'Промежуточный итог',
				'Total'                => 'Итого',
				'SSL Encrypted Payment' => 'Платёж защищён SSL-шифрованием',
				// form-coupon.php.
				'Have a coupon code?'    => 'Есть промокод?',
				'Enter your discount code' => 'Введите код скидки',
				'Apply'                  => 'Применить',
				'Remove coupon'          => 'Удалить купон',
				'Applied Coupons:'       => 'Применённые купоны:',
				// payment-section.php.
				'Payment Method'  => 'Способ оплаты',
				'Payment Methods' => 'Способы оплаты',
				// wallet-payment-disabled.php / wallet-partial-payment.php /
				// wallet-balance.php.
				'Wallet payment'        => 'Оплата кошельком',
				'Sufficient Balance'    => 'Достаточно средств',
				'Insufficient Balance'  => 'Недостаточно средств',
				'Available Balance:'    => 'Доступный баланс:',
				'Part wallet, part card' => 'Частично кошелёк, частично карта',
				'Amount to take from wallet' => 'Сумма списания с кошелька',
				'of'                     => 'из',
				'Use maximum wallet amount for this order' => 'Использовать максимальную сумму кошелька для этого заказа',
				'%1$s from your wallet, %2$s charged to your card.'
					=> '%1$s с вашего кошелька, %2$s будет списано с карты.',
				'Unavailable'            => 'Недоступно',
				'Your wallet credit will be used first' => 'Сначала будут использованы средства кошелька',
				'Your Wallet Balance'    => 'Баланс вашего кошелька',
				'View Transaction History' => 'История операций',
				'Top Up Wallet'          => 'Пополнить кошелёк',
			);
		}

		return isset( $ru[ $original ] ) ? $ru[ $original ] : $translated;
	}

	/**
	 * The two genuine count-driven plurals the theme's checkout templates
	 * have: `form-checkout.php`'s "%d item(s) in your order" cart-count line
	 * and `order-review.php`'s "%d ticket(s)" line — both real `_n()` calls
	 * under the `nera-competitions` domain, so `self::
	 * translate_theme_checkout_strings()`'s plain map can never reach them;
	 * same reasoning as `self::translate_woocommerce_plurals()` above.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $single     Singular source string.
	 * @param string $plural     Plural source string.
	 * @param int    $number     The count being formatted for.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_theme_checkout_plurals( $translated, $single, $plural, $number, $domain ) {
		unset( $plural );
		if ( 'nera-competitions' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}
		if ( ! self::is_account_screen() ) {
			return $translated;
		}

		if ( '%d item in your order' === $single ) {
			return self::ru_plural_form( (int) $number, '%d товар в заказе|%d товара в заказе|%d товаров в заказе' );
		}

		if ( '%d ticket' === $single ) {
			return self::ru_plural_form( (int) $number, '%d билет|%d билета|%d билетов' );
		}

		return $translated;
	}

	/**
	 * Serve this plugin's own Russian copy of the active theme's
	 * `woocommerce/myaccount/form-edit-account.php` override, for the two
	 * strings on it that are literal English baked into the theme's own
	 * markup ("Personal Information", "Password change") — calling no
	 * translation function at all, so no `gettext` filter (including
	 * `self::translate_theme_account_strings()` above) can reach them.
	 * Flagged directly in the client's edit-account screenshot.
	 *
	 * Uses WooCommerce's own `woocommerce_locate_template` filter, the same
	 * one `Nera_SAW_Standalone_Chrome::unoverride_template()` already hooks
	 * for a different purpose (swapping a theme's WooCommerce template for
	 * this plugin's own, on the section's own screens) — this hooks the
	 * same filter independently, for a different template and a different
	 * condition (`self::is_account_screen()` rather than that class's own
	 * `bypassing_theme()`), so the two never compete over the same request.
	 * The replacement file lives outside `templates/woocommerce/` specifically
	 * so the two mechanisms never resolve the same path by coincidence.
	 *
	 * @param string $template      Path WooCommerce resolved (the theme's own file).
	 * @param string $template_name Relative template name, as WooCommerce's
	 *                              own template loader passes it — no
	 *                              `woocommerce/` prefix.
	 * @param string $template_path Template subdirectory WooCommerce was given.
	 * @return string
	 */
	public static function override_theme_account_template( $template, $template_name, $template_path ) {
		unset( $template_path );
		if ( 'myaccount/form-edit-account.php' !== $template_name || is_admin() || 'ru' !== self::current() ) {
			return $template;
		}
		if ( ! self::is_account_screen() ) {
			return $template;
		}

		$ours = NERA_SAW_PLUGIN_DIR . 'templates/myaccount-ru/form-edit-account.php';

		return file_exists( $ours ) ? $ours : $template;
	}

	/**
	 * Russian's three plural forms (one/few/many) from one pipe-separated
	 * string — the same rule as `Nera_SAW_I18n::ru_plural()`, kept as a
	 * small private duplicate here rather than reaching into that class's
	 * own (deliberately protected) implementation; see
	 * `self::translate_woocommerce_plurals()`'s docblock for why this file
	 * needs its own copy rather than reusing that one.
	 *
	 * @param int    $n     The count.
	 * @param string $forms Pipe-separated `one|few|many`.
	 * @return string
	 */
	private static function ru_plural_form( $n, $forms ) {
		$f = explode( '|', $forms );

		$m10  = $n % 10;
		$m100 = $n % 100;

		if ( 1 === $m10 && 11 !== $m100 ) {
			return $f[0];
		}
		if ( $m10 >= 2 && $m10 <= 4 && ( $m100 < 12 || $m100 > 14 ) ) {
			return $f[1];
		}

		return $f[2];
	}

	/**
	 * The plural half of the same string set — `_n()` never calls `gettext`
	 * at all, WordPress routes it through its own `ngettext` filter instead,
	 * so every plural entry in `self::saw_ru_strings()` (every `%s ticket(s)`,
	 * `%s question(s)`, `%s run(s)` pair among them) silently stayed English
	 * until this was added alongside `translate_saw_strings()`. `$translated`
	 * arrives already resolved to whichever of `$single`/`$plural` core's own
	 * (untranslated) pluralisation chose, so it can be looked up in the same
	 * map exactly like `translate_saw_strings()` looks up `$original` — both
	 * the singular and plural English forms are already separate keys in it.
	 *
	 * @param string $translated Text WordPress would otherwise return.
	 * @param string $single     Singular source string.
	 * @param string $plural     Plural source string.
	 * @param int    $number     The count being formatted for.
	 * @param string $domain     Text domain the call was made with.
	 * @return string
	 */
	public static function translate_saw_plurals( $translated, $single, $plural, $number, $domain ) {
		unset( $plural );
		if ( 'nera-strikeawin' !== $domain || is_admin() || 'ru' !== self::current() ) {
			return $translated;
		}

		// Russian has three forms (1 квиз, 2 квиза, 5 квизов); the map below holds
		// one string per English form, so the counted nouns are chosen here by number.
		$forms = array(
			'%s quiz'    => '%s квиз|%s квиза|%s квизов',
			'%s ticket' => '%s билет|%s билета|%s билетов',
			'%s ticket each'                   => '%s билет за каждый|%s билета за каждый|%s билетов за каждый',
			'Perfect score: %s ticket'           => 'Идеальный результат: %s билет|Идеальный результат: %s билета|Идеальный результат: %s билетов',
			'%s question'                      => '%s вопрос|%s вопроса|%s вопросов',
			'%s question · mixed difficulty'   => '%s вопрос · смешанная сложность|%s вопроса · смешанная сложность|%s вопросов · смешанная сложность',
			'%d ticket per correct answer'     => '%d билет за правильный ответ|%d билета за правильный ответ|%d билетов за правильный ответ',
			'%d ticket' => '%d билет|%d билета|%d билетов',
			'%d quiz'    => '%d квиз|%d квиза|%d квизов',
		);
		if ( isset( $forms[ $single ] ) ) {
			return self::ru_plural_form( (int) $number, $forms[ $single ] );
		}

		$ru = self::saw_ru_strings();

		return isset( $ru[ $translated ] ) ? $ru[ $translated ] : $translated;
	}

	/**
	 * The Russian string map shared by `translate_saw_strings()` (gettext) and
	 * `translate_saw_plurals()` (ngettext) — see the docblock above
	 * `translate_saw_strings()` for what this does and does not cover.
	 *
	 * @return array<string, string>
	 */
	private static function saw_ru_strings() {
		static $ru = null;
		if ( null === $ru ) {
			$ru = array(
				// Catalogue card, competition detail, before-you-pay — shared facts.
				'Sold out'                              => 'Продано',
				'%s entries left'                        => 'Осталось: %s',
				'From %s'                                => 'От %s',
				'Only %s left'                            => 'Осталось только %s',
				'Closes %s · Drawn automatically'        => 'Закрывается %s · Розыгрыш автоматически',
				'Drawn automatically'                    => 'Розыгрыш автоматически',
				'Closes %s'                              => 'Закрывается %s',
				'Entries closed %s'                      => 'Приём закрыт %s',
				'Closes'                                 => 'Закрывается',
				'Draw'                                   => 'Розыгрыш',
				'Automatic, once closed'                 => 'Автоматически, после закрытия',
				'Cash alternative'                       => 'Денежный эквивалент',
				'Entries left'                           => 'Осталось билетов',
				'%1$s of %2$s'                           => '%1$s из %2$s',
				'Full terms &amp; conditions'            => 'Полные правила',
				'Random draw, independently witnessed'   => 'Случайный розыгрыш под независимым наблюдением',
				'%1$s question · %2$s stages'            => '%1$s вопрос · %2$s этап',
				'%1$s questions · %2$s stages'           => '%1$s вопросов · %2$s этапов',
				'%s question · mixed difficulty'         => '%s вопрос · смешанная сложность',
				'%s questions · mixed difficulty'        => '%s вопросов · смешанная сложность',
				// Competition detail page.
				'Not found'                              => 'Не найдено',
				'Every entry has gone. Nothing more can be bought for this competition.'
					=> 'Все билеты раскуплены. Больше нельзя купить участие в этом конкурсе.',
				'This competition has closed.'           => 'Этот конкурс закрыт.',
				'See what is open'                       => 'Посмотреть открытые конкурсы',
				'%1$s &middot; tickets &times;%2$d'      => '%1$s &middot; билетов &times;%2$d',
				'Perfect score: %s ticket'                 => 'Идеальный результат: %s билет',
				'Perfect score: %s tickets'                => 'Идеальный результат: %s билетов',
				'%1$s questions, %2$d seconds each.'     => '%1$s вопросов, по %2$d секунд на каждый.',
				'%1$s questions, %2$s stages'            => '%1$s вопросов, %2$s этапов',
				'%s questions, in random order'          => '%s вопросов, в случайном порядке',
				'%s, in random order'                    => '%s, в случайном порядке',
				'Stage %1$d · %2$s · %3$s'               => 'Этап %1$d · %2$s · %3$s',
				'%s ticket each'                          => '%s билет за каждый',
				'%s tickets each'                        => '%s билетов за каждый',
				'%s ticket'                               => '%s билет',
				'%s tickets'                              => '%s билетов',
				'questions'                               => 'вопросов',
				'%ds'                                      => '%dс',
				'per question'                            => 'на вопрос',
				// Competition hub's "How to earn tickets" guide
				// (class-frontend.php) — plain esc_html__() calls, not routed
				// through Nera_SAW_I18n or the ACF field i18n side-table, so
				// unlike most of this file's own copy these had no
				// translation anywhere yet. Found during the broader
				// self-translate pass's follow-up sweep of the 192 supplied-
				// JSON keys not yet wired anywhere in this codebase.
				'All entries'                              => 'Все участия',
				'How to earn tickets'                      => 'Как получить билеты',
				'Use a quiz'                                 => 'Используйте квиз',
				'Answer every question in the quiz'        => 'Ответьте на каждый вопрос',
				'Player tip'                                => 'Совет игроку',
				'Stay on this page while you play'         => 'Оставайтесь на этой странице во время игры',
				// "My runs & tickets" account page (client findings #2/#45/#46).
				'Ready to play'                             => 'Готово к игре',
				'Completed'                                  => 'Завершено',
				'Your quizzes, tickets and draw results will appear here.'
					=> 'Здесь появятся ваши квизы, билеты и результаты розыгрышей.',
				// My Account hub rebuild (client findings #2/#45/#46) —
				// menu-item labels for the three new account endpoints, plus
				// the hub screen's own stat tiles and back link.
				'My tickets'                         => 'Мои билеты',
				'No quizzes found.' => 'Квизы не найдены.',
				'Up to %d tickets per quiz' => 'До %d билетов за квиз',
				'quizzes' => 'квизов',
				'This quiz was closed after it was interrupted. Please contact support and we will restore it.' => 'Этот квиз был закрыт после прерывания. Свяжитесь с поддержкой, и мы его восстановим.',
				'Start the quiz' => 'Начать квиз',
				'Each quiz is played in full. Pick the tier you entered with.' => 'Каждый квиз проходится до конца. Выберите уровень, с которым вы участвуете.',
				'Your quiz is still starting. Please try again.' => 'Ваш квиз ещё запускается. Попробуйте ещё раз.',
				'You have no quizzes left for this tier. Buy an entry to play.' => 'На этом уровне у вас не осталось квизов. Купите участие, чтобы играть.',
				'There is no quiz to continue.' => 'Нет квиза, который можно продолжить.',
				'We could not bring your quiz back. Please try again.' => 'Не удалось вернуть ваш квиз. Попробуйте ещё раз.',
				'This quiz is not finished yet.' => 'Этот квиз ещё не завершён.',
				'Quiz not found.' => 'Квиз не найден.',
				'Not your quiz.' => 'Это не ваш квиз.',
				'This is not your quiz.' => 'Это не ваш квиз.',
				'Only a finished quiz can be shared.' => 'Поделиться можно только завершённым квизом.',
				'Sorry, this competition does not have enough tickets left to cover that many quizzes at this tier. Try a smaller quantity, another tier, or check back once the draw refreshes.' => 'К сожалению, в этом конкурсе не осталось столько билетов для такого числа квизов на этом уровне. Выберите меньшее количество, другой уровень или загляните позже, когда розыгрыш обновится.',
				'Sorry, %s no longer has enough tickets left for the quizzes in your basket. Please lower the quantity or remove it to continue.' => 'К сожалению, в конкурсе %s больше не хватает билетов для квизов в вашей корзине. Уменьшите количество или удалите его, чтобы продолжить.',
				'Draw results'                              => 'Результаты розыгрышей',
				'Responsible play'                          => 'Ответственная игра',
				'Quizzes unplayed'                              => 'Несыгранные квизы',
				'Tickets live'                               => 'Активные билеты',
				'Account'                                    => 'Аккаунт',
				'Log out'                                    => 'Выйти',
				// The hub's "Account details" row label is this plugin's own
				// string (domain 'nera-strikeawin', translate_saw_strings) —
				// a different gettext call from wc_get_account_menu_items()'s
				// own 'Account details' (domain 'woocommerce', translated
				// above by translate_theme_account_strings), so it needs its
				// own entry here despite the identical English text.
				'Account details'                           => 'Данные аккаунта',
				// Offline draw entry (client follow-up on Draw results) — the
				// "Sold out" badge's own "closed for a different reason"
				// sibling, and the per-prize winning-number line on Draw
				// results (styled after lottery-for-woocommerce's own
				// instant-win account tab).
				'Draw End'                                   => 'Розыгрыш окончен',
				'Reassurance'                                => 'Гарантии',
				'Entry %s'                                   => 'Номер %s',
				'difficulty bands'                        => 'уровней сложности',
				'%s question'                             => '%s вопрос',
				'%s questions'                            => '%s вопросов',
				'Perfect score, %s'                         => 'Идеальный результат, %s',
				// Before-you-pay.
				'%1$s tier · tickets ×%2$d · %3$s'       => '%1$s · билетов ×%2$d · %3$s',
				'%s quiz'                                   => '%s квиз',
				'%s quizzes'                                  => '%s квизов',
				'Questions'                               => 'Вопросы',
				'%1$s, in %2$s stages'                   => '%1$s, в %2$s этапах',
				'Timer'                                    => 'Таймер',
				'%d seconds per question'                 => '%d секунд на вопрос',
				'First name'                               => 'Имя',
				'Last name'                                => 'Фамилия',
				'%s (optional)'                            => '%s (необязательно)',
				'Email for your receipt and draw reminders' => 'Email для чека и напоминаний о розыгрыше',
				'Country'                                  => 'Страна',
				'I am over 18 and agree to the terms and conditions.' => 'Мне есть 18 лет, и я принимаю правила и условия.',
				'I am 18 or over and accept the terms and conditions and the competition rules.' => 'Мне есть 18 лет, и я принимаю условия и правила конкурса.',
				'Correct answers in each quiz earn tickets in the draw.' => 'Верные ответы в каждом квизе приносят билеты в розыгрыше.',
				'Each quiz is played against the clock. Every correct answer earns tickets in this draw.' => 'Каждый квиз идёт на время. Каждый правильный ответ приносит билеты в этом розыгрыше.',
				'Tap an answer to lock it in. There is no second tap, so choose with care.' => 'Нажмите на ответ, чтобы зафиксировать его. Второго нажатия нет, поэтому выбирайте внимательно.',
				'Every correct answer earns tickets in this draw. One order can include several quizzes, and each quiz adds its tickets to the same entry.' => 'Каждый правильный ответ приносит билеты в этом розыгрыше. В один заказ можно включить несколько квизов, и билеты каждого квиза попадают в одно и то же участие.',
				'Refreshing, using the back button, or leaving mid-quiz will ask you to confirm. The countdown keeps running on the server, so time you spend away still counts.' => 'При обновлении страницы, нажатии «Назад» или выходе посреди квиза вас попросят подтвердить действие. Обратный отсчёт идёт на сервере, поэтому время вне страницы тоже засчитывается.',
				'Tick both boxes to continue'             => 'Отметьте оба поля, чтобы продолжить',
				'Tick the box to continue'                => 'Отметьте поле, чтобы продолжить',
				'End quiz and see my results'               => 'Завершить квиз и посмотреть результаты',
				'If you close this window the quiz ends. Tickets you have already won are kept.' => 'Если вы закроете это окно, квиз завершится. Уже выигранные билеты сохранятся.',
				'End this quiz?'                            => 'Завершить этот квиз?',
				'Ending the quiz finishes it now. Tickets you have already won are kept. This cannot be undone.' => 'Квиз завершится сразу. Уже выигранные билеты сохранятся. Отменить это действие нельзя.',
				'Keep my quiz'                              => 'Вернуться к квизу',
				'End quiz anyway'                           => 'Всё равно завершить квиз',
				'Your quiz was interrupted'                 => 'Ваш квиз был прерван',
				'Pick up where you left off. It is held for you until %s.' => 'Продолжите с того места, где остановились. Квиз сохранён для вас до %s.',
				'OK'                                       => 'Хорошо',
				'Quiz in progress'                          => 'Квиз идёт',
				'Continue your quiz'                        => 'Продолжить квиз',
				'Pick up where you left off.'              => 'Продолжите с того места, где остановились.',
				'Your quiz was interrupted. It is held for you until %s.' => 'Ваш квиз прерван. Он сохранён для вас до %s.',
				'You have a quiz in progress. Finish it before you start another.' => 'У вас идёт квиз. Завершите его, прежде чем начинать новый.',
				'Your last quiz was interrupted'            => 'Ваш последний квиз был прерван',
				'It has been closed. Contact support and we will restore it. Your other quizzes are unaffected.' => 'Он закрыт. Свяжитесь с поддержкой, и мы его восстановим. Остальные ваши квизы не затронуты.',
				'Last quiz interrupted and closed'          => 'Последний квиз прерван и закрыт',
				'Quizzes interrupted'                         => 'Прерванных квизов',
				'Most this quiz'                           => 'Максимум за квиз',
				// Play screen (before a run starts).
				'Please <a href="%s">log in</a> to use your quizzes and earn tickets.'
					=> 'Пожалуйста, <a href="%s">войдите</a>, чтобы играть в свои квизы и получать билеты.',
				'No quizzes to play'                         => 'Нет квизов для игры',
				'1 quiz to play'                            => '1 квиз доступен',
				'%d quizzes to play'                         => 'Доступно квизов: %d',
				'Play quiz'                                => 'Играть',
				'Buy a quiz'                                => 'Купить квиз',
				'No quizzes left for this competition. <a href="%s">Buy an entry</a> to play.'
					=> 'Квизов для этого конкурса не осталось. <a href="%s">Купите участие</a>, чтобы играть.',
				// The quiz run app (src/App.vue), via Nera_SAW_Frontend's 'strings'.
				'Loading your entry…'                     => 'Загружаем вашу попытку…',
				'View competition'                        => 'Смотреть конкурс',
				'Play again'                               => 'Играть снова',
				'Choose an answer, then confirm to lock it in.' => 'Выберите ответ, затем подтвердите, чтобы зафиксировать его.',
				'Checking…'                                => 'Проверка…',
				'Next question'                           => 'Следующий вопрос',
				'See my results'                          => 'Посмотреть результаты',
				'Correct. %d tickets earned.'             => 'Правильно. Получено билетов: %d.',
				'Wrong. The correct answer was: %s'       => 'Неверно. Правильный ответ: %s',
				"Time up, no answer counted. The correct answer was: %s" => 'Время вышло, ответ не засчитан. Правильный ответ: %s',
				'Wrong. No tickets.'                     => 'Неверно. Билеты не начислены.',
				'Time up. No answer counted.'            => 'Время вышло. Ответ не засчитан.',
				'Leave this page? The timer keeps running and unanswered questions score zero.'
					=> 'Покинуть страницу? Таймер продолжает идти, а вопросы без ответа дают ноль баллов.',
				'Leave the quiz?'                         => 'Покинуть викторину?',
				'The countdown keeps running on the server while you are away. Any question you have not submitted scores zero.'
					=> 'Отсчёт времени на сервере продолжается, пока вас нет. Любой неотправленный вопрос даёт ноль баллов.',
				'This answer is already saved. If you leave now, every question you have not reached scores zero.'
					=> 'Этот ответ уже сохранён. Если вы уйдёте сейчас, все оставшиеся вопросы получат ноль баллов.',
				'Keep playing'                            => 'Продолжить игру',
				'Leave anyway'                            => 'Всё равно уйти',
				'Adding your tickets to the draw…'        => 'Добавляем ваши билеты в розыгрыш…',
				'Your ticket numbers'                     => 'Номера ваших билетов',
				'%d quizzes left for this competition'       => 'Осталось квизов для этого конкурса: %d',
				'%d quizzes left on %s'                      => 'Квизов осталось: %d на уровне %s',
				'%d quiz left on %s'                       => 'Квизов осталось: %d на уровне %s',
				'Enter for %1$s (%2$s)'                   => 'Участвовать за %1$s (%2$s)',
				'%d quiz'                                  => 'квизов: %d',
				'%d quizzes'                                 => 'квизов: %d',
				'Fewer quizzes'                              => 'Меньше квизов',
				'More quizzes'                               => 'Больше квизов',
				'Closed'                                  => 'Закрыто',
				'%s left'                                 => 'Осталось %s',
				'Time left'                               => 'Осталось времени',
				'Wallet'                                  => 'Кошелёк',
				'Part wallet, part card'                  => 'Часть кошельком, часть картой',
				'Pay with'                                => 'Способ оплаты',
				'Your Wallet Balance' => 'Баланс вашего кошелька',
				'Balance after this order: %s' => 'Баланс после этого заказа: %s',
				'Insufficient balance — your wallet is empty, so Wallet payment cannot be used for this order.' => 'Недостаточно средств — ваш кошелёк пуст, поэтому оплатить этот заказ кошельком нельзя.',
				'Insufficient balance — your Wallet Balance of %1$s does not cover this Basket Total of %2$s.' => 'Недостаточно средств — баланса кошелька %1$s не хватает на сумму корзины %2$s.',
				'Top Up Wallet' => 'Пополнить кошелёк',
				'%1$s from wallet, %2$s by card' => '%1$s с кошелька, %2$s картой',
				'Your wallet credit will be used first: %1$s from wallet, %2$s to your card' => 'Сначала будут использованы средства кошелька: %1$s с кошелька, %2$s с карты',
				'Please confirm your age and the rules on the previous screen before you pay.' => 'Прежде чем платить, подтвердите возраст и правила на предыдущем экране.',
				'Your basket has changed since this was opened. Check the new total, tick the box and pay again.' => 'Корзина изменилась с тех пор, как это окно было открыто. Проверьте новую сумму, отметьте галочку и оплатите снова.',
				'Wallet top-ups are switched off.'        => 'Пополнение кошелька отключено.',
				'You can top up at most %s at a time.'    => 'За один раз можно пополнить не более %s.',
				'You have reached the daily top-up limit of %s. Please try again tomorrow.' => 'Вы достигли дневного лимита пополнения: %s. Попробуйте завтра.',
				'The daily top-up limit is %1$s. You have topped up %2$s today, so you can add %3$s more.' => 'Дневной лимит пополнения: %1$s. Сегодня вы уже пополнили %2$s, поэтому можно добавить ещё %3$s.',
				'Previous'                                => 'Назад',
				'Next'                                    => 'Далее',
				'%1$d to %2$d of %3$d'                       => '%1$d до %2$d из %3$d',
				'Completed quizzes pages'                    => 'Страницы завершённых квизов',
				'We could not add your tickets right now.' => 'Не удалось добавить билеты прямо сейчас.',
				'Try again'                                 => 'Повторить',
				'Something went wrong. Please contact support and we will investigate and restore your quiz.'
					=> 'Что-то пошло не так. Пожалуйста, свяжитесь с поддержкой, мы разберёмся и восстановим ваш квиз.',
				'Quiz reference'                           => 'Номер квиза',
				'Quiz language'                           => 'Язык викторины',
				'Questions and answers will appear in this language' => 'Вопросы и ответы будут показаны на этом языке',
				'Question %1$d of %2$d'                  => 'Вопрос %1$d из %2$d',
				'Worth %d tickets'                        => 'Даёт %d билетов',
				'Worth %d ticket'                         => 'Даёт %d билет',
				'Tickets'                                  => 'Билеты',
				'Stage %1$d of %2$d · %3$s'              => 'Этап %1$d из %2$d · %3$s',
				'+%1$d banked. %2$d tickets total.'      => '+%1$d начислено. Всего билетов: %2$d.',
				"Time's up. %d tickets total."            => 'Время вышло. Всего билетов: %d.',
				'Not this time. %d tickets total.'        => 'На этот раз мимо. Всего билетов: %d.',
				'Stage %1$d of %2$d'                      => 'Этап %1$d из %2$d',
				// Per-stage headlines (Nera_SAW_Frontend's stageBreakHeadline_1..5,
				// read by src/App.vue's t('stageBreakHeadline_' + stageNo, …)) — same
				// fixed-vocabulary treatment as the rest of this map.
				'Warming up'                                => 'Разминка',
				'Stepping up'                                => 'Прибавляем обороты',
				'Getting serious'                           => 'Переходим к серьёзному',
				'Into the hard part'                        => 'Самая сложная часть',
				'Final stretch'                              => 'Финишная прямая',
				'Quiz complete'                             => 'Квиз завершён',
				"You're in the draw"                      => 'Вы участвуете в розыгрыше',
				'%1$d tickets banked from %2$d correct answers.' => 'Начислено билетов: %1$d за %2$d правильных ответов.',
				'No tickets from this quiz'                     => 'Этот квиз не принёс билетов',
				'No tickets from this quiz. No answer was correct before the clock ran out.' => 'Этот квиз не принёс билетов. Ни один ответ не был верным до истечения времени.',
				'%1$d of %2$d correct, but not enough to bank a ticket.' => 'Правильных ответов: %1$d из %2$d, этого недостаточно для билета.',
				'Score'                                     => 'Результат',
				'%1$d of %2$d correct'                    => '%1$d из %2$d правильно',
				'Tickets earned'                          => 'Получено билетов',
				'Your entry numbers'                      => 'Номера ваших билетов',
				'+%d more'                                  => 'ещё +%d',
				"Numbers are issued in order as tickets are earned. The draw itself is random and independently witnessed." => 'Номера выдаются по порядку по мере получения билетов. Сам розыгрыш случаен и проходит под независимым наблюдением.',
				"Random draw, independently witnessed. You'll be notified either way."
					=> 'Случайный розыгрыш под независимым наблюдением. Мы сообщим вам о результате в любом случае.',
				'Draw: %s'                                 => 'Розыгрыш: %s',
				'No tickets were earned, so there is no entry in this draw, and no refund is due.'
					=> 'Билеты не были начислены, поэтому участия в розыгрыше нет, и возврат средств не производится.',
				'The draw closes %s.'                     => 'Розыгрыш закрывается %s.',
				'Play another quiz'                        => 'Сыграть ещё раз',
				'Back to competitions'                    => 'Назад к конкурсам',
				'Enter another competition'                => 'Участвовать в другом конкурсе',
				// Result-screen overlays (templates/standalone/result-screen/*.php) —
				// admin-editable ACF defaults (Nera_SAW_Standalone_Result_Screen::copy()),
				// same treatment as everything else: only the fallback English text
				// used when the field itself is empty, same as this whole map.
				"You're in the draw!"                     => 'Вы участвуете в розыгрыше!',
				'Your entry is confirmed, fingers crossed!' => 'Ваше участие подтверждено, держим кулачки!',
				'Good luck!'                                => 'Удачи!',
				'Got it!'                                   => 'Понятно!',
				'Thanks for entering!'                      => 'Спасибо за участие!',
				'Not this time, but every entry brings you closer. There are always more competitions to enter!'
					=> 'На этот раз не повезло, но каждая попытка приближает вас к победе. Впереди ещё много конкурсов!',
				'Browse more competitions'                  => 'Смотреть другие конкурсы',
				// Entry gate (age/language pop-up).
				'Close'                                      => 'Закрыть',
				'Before you start'                          => 'Прежде чем начать',
				'Welcome to %s'                             => 'Добро пожаловать в %s',
				'%s is for players aged 18 and over.'       => '%s предназначен для игроков от 18 лет.',
				"I'm 18 or over, enter"                     => 'Мне есть 18, войти',
				"I'm under 18"                              => 'Мне нет 18',
				'Sorry, you need to be 18 or over to play.' => 'К сожалению, играть можно только с 18 лет.',
				'Back'                                      => 'Назад',
				'Terms'                                     => 'Условия',
				'Privacy policy'                            => 'Политику конфиденциальности',
				'By entering you accept our %1$s and %2$s.' => 'Входя, вы принимаете наши %1$s и %2$s.',
				'Choose your language'                      => 'Выберите язык',
				'Verified: you have confirmed you are over 18.' => 'Подтверждено: вы указали, что вам больше 18 лет.',
				'Continue'                                   => 'Продолжить',
				'I confirm that I am 18 or over.'           => 'Я подтверждаю, что мне есть 18 лет.',
				'This is a self-declaration. Nothing is recorded against your account.'
					=> 'Это самостоятельное подтверждение. Оно нигде не фиксируется в вашем аккаунте.',
				'Enter'                                      => 'Продолжить',
				// Language toggle.
				'Language'                                    => 'Язык',
				// Walkthrough.
				'Walkthrough, step %1$d of %2$d'             => 'Инструкция, шаг %1$d из %2$d',
				'Close the walkthrough'                      => 'Закрыть инструкцию',
				'%1$d of %2$d'                                => '%1$d из %2$d',
				'Example ladder'                              => 'Пример лестницы уровней',
				'Easy'                                         => 'Легко',
				'Medium'                                       => 'Средне',
				'Hard'                                         => 'Сложно',
				'Expert'                                       => 'Эксперт',
				'%s each'                                      => 'по %s',
				'Try it again'                                 => 'Попробовать ещё раз',
				'Walkthrough steps'                            => 'Шаги инструкции',
				'Previous step'                                => 'Предыдущий шаг',
				'Step %1$d of %2$d'                           => 'Шаг %1$d из %2$d',
				'Next step'                                    => 'Следующий шаг',
				'Example timer, %d seconds'                   => 'Пример таймера, %d секунд',
				// Nera_SAW_Competition_Config::reward_label() — the per-level reward
				// line shown on the stage-break screen and the per-question badge.
				'%d ticket per correct answer'                => '%d билет за правильный ответ',
				'%d tickets per correct answer'               => '%d билетов за правильный ответ',
				// Order-line tier badge and run stats (class-cart-entry.php) —
				// found still English on the order-details/view-order
				// screenshot, during the broader self-translate pass. Already
				// has supplied Russian in the dev-build JSON file (these are
				// exact matches, not this plugin's own translation).
				'Tier'                  => 'Уровень',
				'%1$s to %2$s / quiz'     => 'от %1$s до %2$s / квиз',
				' / quiz'                => ' / квиз',
				// class-product-frontend.php's tier-picker widget (JS i18n
				// via wp_localize_script) — no leading space, a different
				// call site than the two above.
				'/ quiz'                 => '/ квиз',
				'Quizzes purchased'        => 'Куплено квизов',
				'Quizzes in progress'      => 'Квизов в процессе',
				'Quizzes completed'        => 'Сыграно квизов',
				'Quizzes remaining'        => 'Осталось квизов',
				// Standalone-section page titles for the 5 new legal/help
				// child pages (class-standalone-legal-pages.php) — these use
				// this plugin's own 'nera-strikeawin' domain since the
				// registry itself defines the title, not the sibling plugin
				// being mirrored.
				'Terms and Conditions'  => 'Условия использования',
				'Privacy Policy'        => 'Политика конфиденциальности',
				'Complaints'            => 'Жалобы',
				'Help and support'      => 'Помощь и поддержка',
				'Our commitment to player protection'
					=> 'Наши обязательства по защите игроков',
				// Settings, Follow links card.
				'Facebook URL'          => 'Ссылка на Facebook',
			);
		}

		return $ru;
	}

	/**
	 * Put the question bank under Polylang.
	 *
	 * @param array $types    Post types Polylang manages.
	 * @param bool  $is_settings Whether Polylang is drawing its settings screen.
	 * @return array
	 */
	public static function translate_questions( $types, $is_settings = false ) {
		unset( $is_settings );

		$types[ Nera_SAW_Question_CPT::POST_TYPE ] = Nera_SAW_Question_CPT::POST_TYPE;

		return $types;
	}

	/**
	 * Is there a multilingual engine at all?
	 *
	 * @return bool
	 */
	public static function engine_present() {
		return function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' );
	}

	/**
	 * Every language code this site declares, in Polylang's order.
	 *
	 * Empty when there is no engine — deliberately not `array( 'en' )`. A site with
	 * no plugin has not declared a language; it simply has one, and a caller asking
	 * for the list is asking a question that only makes sense when languages are
	 * something the site manages.
	 *
	 * @return array<int, string>
	 */
	public static function codes() {
		if ( ! self::engine_present() ) {
			return array();
		}

		$codes = pll_languages_list( array( 'fields' => 'slug' ) );

		return is_array( $codes ) ? array_values( array_filter( array_map( 'strval', $codes ) ) ) : array();
	}

	/**
	 * Is there a choice to offer?
	 *
	 * The switcher, the entry gate's language buttons and `hreflang` all hang off
	 * this. One language is not a choice, so nothing is rendered.
	 *
	 * @return bool
	 */
	public static function is_multilingual() {
		return count( self::codes() ) > 1;
	}

	/**
	 * Does this site serve that language?
	 *
	 * @param string $code Language code.
	 * @return bool
	 */
	public static function has( $code ) {
		$code = sanitize_key( (string) $code );

		return '' !== $code && in_array( $code, self::codes(), true );
	}

	/**
	 * The site's default language.
	 *
	 * @return string
	 */
	public static function default_code() {
		if ( ! self::engine_present() ) {
			return self::FALLBACK;
		}

		$default = (string) pll_default_language( 'slug' );

		return '' !== $default ? $default : self::FALLBACK;
	}

	/**
	 * The language being served this request.
	 *
	 * In order, first hit wins — §5 of the plan, plus a fourth answer this class
	 * added since:
	 *
	 *   1. An explicit switch carried by this request (the header toggle)
	 *   2. Remembered in a plain cookie by `self::remember_in_cookie()`
	 *   3. Polylang's own resolution: URL, then cookie, then user preference
	 *   4. The site default
	 *
	 * Deliberately not `sessionStorage`. The prototype can use it because it
	 * translates the DOM after load; this section is rendered by PHP, so the
	 * language has to be known before any markup is written and JavaScript arrives
	 * too late to be asked. Switching is a page load, not a repaint — which is also
	 * what makes a translated page linkable and the toggle work with scripting off.
	 *
	 * Step 2 exists because two things this section does never carry `saw_lang` in
	 * their own request at all: WooCommerce re-renders the whole checkout order
	 * review over AJAX within a second of the page loading (and again on every
	 * change), and the quiz app's own `fetch()` calls (`src/api.js`) hit this
	 * plugin's REST routes with nothing but a run ID and an answer — no query
	 * string, no referer read. A `WC()->session` value was tried here first, since
	 * `Nera_SAW_Standalone_Basket::stamp_context()` uses exactly that session for
	 * a similar reason — but `WC_Session_Handler` only ever loads a signed-in
	 * player's stored session on requests that run WooCommerce's own `wp_loaded`
	 * bootstrap, which a bare custom REST route never triggers, so
	 * `WC()->session->get()` came back empty on every quiz-run request even
	 * though the exact same value was sitting in that session's own DB row
	 * (confirmed directly against `wp_woocommerce_sessions`). A plain cookie has
	 * no such bootstrap dependency: the browser attaches it to every same-origin
	 * request, `fetch()` included, with nothing extra to opt into.
	 *
	 * @return string
	 */
	public static function current() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading a display preference, not acting on one.
		$asked = isset( $_REQUEST[ self::SWITCH_ARG ] ) ? sanitize_key( wp_unslash( $_REQUEST[ self::SWITCH_ARG ] ) ) : '';
		if ( '' !== $asked && self::has( $asked ) ) {
			return $asked;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Recommended -- reading a display preference, not acting on one.
		$remembered = isset( $_COOKIE[ self::SWITCH_ARG ] ) ? sanitize_key( $_COOKIE[ self::SWITCH_ARG ] ) : '';
		if ( '' !== $remembered && self::has( $remembered ) ) {
			return $remembered;
		}

		if ( self::engine_present() && function_exists( 'pll_current_language' ) ) {
			$current = (string) pll_current_language( 'slug' );
			if ( '' !== $current ) {
				return $current;
			}
		}

		return self::default_code();
	}

	/**
	 * Remember the language this request is being served in on a plain cookie,
	 * so a later request that carries no `saw_lang` of its own — the checkout
	 * order-review AJAX refresh, every quiz-run REST call — still resolves it
	 * correctly via `self::current()`'s step 2. See that method's docblock for
	 * why a cookie rather than the `WC()->session` this used at first.
	 *
	 * Hooked on `template_redirect`: early enough that headers have not gone out
	 * yet (a cookie set any later is silently dropped), late enough that the main
	 * query — and so `self::current()` — is already resolved.
	 */
	public static function remember_in_cookie() {
		if ( headers_sent() ) {
			return;
		}

		$current = self::current();
		if ( '' === $current ) {
			return;
		}

		self::remember_in_polylang_cookie( $current );
		self::keep_out_of_page_cache( $current );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read for a same-request equality check, never output or stored.
		$stored = isset( $_COOKIE[ self::SWITCH_ARG ] ) ? (string) $_COOKIE[ self::SWITCH_ARG ] : '';

		if ( $current === self::default_code() ) {
			/*
			 * Nothing to carry for the default language, but a stale cookie from an
			 * earlier switch away from it must not be left behind: hidden_field()
			 * omits saw_lang for the default too, so a GET form hop back to it often
			 * lands on a bare URL with no saw_lang of its own — and without this,
			 * self::current() would keep reading the old cookie on every such
			 * request afterwards and silently reverting the page back to it. Found
			 * exactly this way: browsing in English right after a Russian session
			 * still produced a Russian order-received redirect on the next
			 * saw_lang-less GET form hop.
			 */
			if ( '' !== $stored ) {
				setcookie( self::SWITCH_ARG, '', time() - YEAR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false );
			}
			return;
		}

		/*
		 * Written on every non-default-language response, without HttpOnly, so
		 * self::cached_page_fallback() can read it from document.cookie and its
		 * one-day expiry runs from the latest visit.
		 */
		setcookie(
			self::SWITCH_ARG,
			$current,
			time() + DAY_IN_SECONDS,
			COOKIEPATH ? COOKIEPATH : '/',
			COOKIE_DOMAIN,
			is_ssl(),
			false
		);
	}

	/**
	 * Keep a page out of shared caches when its language came from a cookie.
	 *
	 * A bare URL rendered in a non-default language only because of a cookie
	 * (this plugin's or Polylang's) would otherwise be stored by a host page
	 * cache under that URL and served to visitors who never chose it. Keyed on
	 * the outcome rather than on which cookie won, so any cookie-driven
	 * resolution is covered. A `saw_lang` in the URL makes the cache key differ
	 * already, and hosts do not cache signed-in visitors.
	 *
	 * @param string $current Language code this request resolved to.
	 */
	protected static function keep_out_of_page_cache( $current ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only.
		if ( isset( $_REQUEST[ self::SWITCH_ARG ] ) || $current === self::default_code() || is_user_logged_in() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Vary: Cookie', false );
	}

	/**
	 * Also set Polylang's own cookie, so the language survives a plain page
	 * load, a bookmark, or a link from outside the section while signed out —
	 * the thing `self::SWITCH_ARG`'s own cookie, by itself, never gave a
	 * reader, because nothing outside this plugin's own resolver in
	 * `self::current()` ever looks at it. Client finding #8.
	 *
	 * Routed through Polylang's own `PLL_Cookie::set()` rather than a raw
	 * `setcookie()` so this picks up whatever cookie name, domain, samesite
	 * and expiration Polylang (or a filter on its own hooks) is actually
	 * configured with, instead of this plugin guessing at a second copy of
	 * that policy. A no-op when Polylang is absent, per the class docblock.
	 *
	 * @param string $current Language code this request resolved to.
	 */
	protected static function remember_in_polylang_cookie( $current ) {
		if ( ! class_exists( 'PLL_Cookie' ) ) {
			return;
		}

		PLL_Cookie::set( $current );
	}

	/**
	 * Recover the remembered language when a page cache answers without PHP.
	 *
	 * A host-level page cache serves the default-language copy to every visitor
	 * whose URL carries no `saw_lang`, so `self::current()` never sees the cookie.
	 * When the cookie names another language, the page arrived in a different one
	 * and the URL has no `saw_lang` yet, this reloads the same URL with it added:
	 * a query string bypasses the cache, and the reloaded URL then carries
	 * `saw_lang`, so the check cannot fire twice. The cookie must therefore stay
	 * readable from JS (see `self::remember_in_cookie()`).
	 *
	 * Logged-in visitors are skipped: hosts never serve them cached copies.
	 */
	public static function cached_page_fallback() {
		if ( is_user_logged_in() || ! class_exists( 'Nera_SAW_Router' ) || ! Nera_SAW_Router::is_standalone_screen() ) {
			return;
		}

		$others = array_values( array_diff( self::codes(), array( self::default_code() ) ) );
		if ( ! $others ) {
			return;
		}

		printf(
			'<script id="nera-saw-lang-fallback">(function(){try{var m=document.cookie.match(/(?:^|;\\s*)%1$s=([a-z0-9_-]+)/);if(!m||%2$s.indexOf(m[1])<0)return;var c=m[1],l=(document.documentElement.lang||"").toLowerCase();if(l===c||l.indexOf(c+"-")===0)return;var u=new URL(location.href);if(u.searchParams.has("%1$s"))return;u.searchParams.set("%1$s",c);location.replace(u.href);}catch(e){}})();</script>' . "\n",
			esc_js( self::SWITCH_ARG ),
			wp_json_encode( $others )
		);
	}

	/**
	 * A hidden `<input>` carrying the language being served, for a GET form
	 * whose submission would otherwise drop it.
	 *
	 * A browser submitting a GET form discards whatever query string is
	 * already in the form's `action` and replaces it with the form's own
	 * fields — `self::carry_current_language()`'s `user_trailingslashit`
	 * hook only ever helps a plain `<a href>`, never this. The entry gate's
	 * own form already works around this one field at a time via
	 * `Nera_SAW_Language_Switcher::gate_return_fields()`; this is the same
	 * fix as a one-line call for every other GET form in the section
	 * (`before-you-pay`'s checkout form, the competition page's buy form) and
	 * for the actual WooCommerce checkout form, which has no form of its own
	 * to add a field to — this is hooked onto it instead.
	 *
	 * Echoes nothing for the default language — there is nothing to carry.
	 */
	public static function hidden_field() {
		$current = self::current();
		if ( '' === $current || $current === self::default_code() ) {
			return;
		}

		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::SWITCH_ARG ), esc_attr( $current ) );
	}

	/**
	 * Carry the language being served onto every link inside the section.
	 *
	 * The header toggle and the entry gate both build their own link explicitly —
	 * `add_query_arg( self::SWITCH_ARG, $code, $here )` — but ordinary navigation
	 * (the logo, the back link, a competition card, a CTA button) is built the
	 * plain way, with `get_permalink()` or `Nera_SAW_Router::url()`, and knows
	 * nothing about a language that was never in its own URL to begin with.
	 * Without this, choosing Russian on one screen and then following any link
	 * that is not the toggle itself lands back in English — the section's own
	 * `saw_lang` was never in that link, and these pages are not Polylang's to
	 * carry a language across on their own (only the question bank is under its
	 * management; see `translate_questions()` above).
	 *
	 * Hooked on `user_trailingslashit` rather than `home_url`: every permalink
	 * builder — `get_page_link()`, `get_post_permalink()`, and
	 * `Nera_SAW_Router::url()`'s own fallback — passes through it exactly once,
	 * and always last, after its own trailing slash is already settled. Hooking
	 * `home_url` instead was tried first and shipped a bug: `_get_page_link()`
	 * calls `home_url( $path )` and only trailing-slashes the result afterwards,
	 * so a query string added inside the `home_url` filter was still there when
	 * `user_trailingslashit()` ran next — turning
	 * `…/how-it-works/?saw_lang=ru` into `…/how-it-works?saw_lang=ru/`, a link
	 * WordPress happily builds and no less broken for it. Running after that
	 * step instead of before it is what avoids the whole class of bug rather
	 * than one instance of it.
	 *
	 * One hook point, rather than a `saw_lang` clause written into every
	 * template that prints an `href`. Guarded to the section's own path so a
	 * link to anywhere else this fires for — the main site, the admin, a feed —
	 * is never touched.
	 *
	 * @param string $url The URL (or, for a route built path-first, the bare
	 *                    path) with its trailing slash already applied.
	 * @return string
	 */
	public static function carry_current_language( $url ) {
		if ( is_admin() ) {
			return $url;
		}

		$lang = self::current();
		if ( $lang === self::default_code() ) {
			return $url;
		}

		if ( ! class_exists( 'Nera_SAW_Router' ) ) {
			return $url;
		}
		if ( ! Nera_SAW_Router::path_in_section( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			return $url;
		}

		// Already explicit -- the toggle's own link, or this filter having already
		// run once earlier in the same build-up of a URL -- so leave it alone
		// rather than layering a second copy of the argument on top.
		if ( false !== strpos( $url, self::SWITCH_ARG . '=' ) ) {
			return $url;
		}

		return add_query_arg( self::SWITCH_ARG, $lang, $url );
	}

	/**
	 * Fold a second query string into the first on an account endpoint URL.
	 *
	 * WooCommerce runs the bare endpoint path through `user_trailingslashit`,
	 * where carry_current_language() adds the language argument, and then
	 * appends the permalink's own query (which already holds it) after a
	 * second `?`. Merging the parts leaves each argument once.
	 *
	 * @param string $url Endpoint URL.
	 * @return string
	 */
	public static function merge_endpoint_query( $url ) {
		if ( substr_count( (string) $url, '?' ) < 2 ) {
			return $url;
		}

		$fragment = '';
		$hash     = strpos( $url, '#' );
		if ( false !== $hash ) {
			$fragment = substr( $url, $hash );
			$url      = substr( $url, 0, $hash );
		}

		$parts = explode( '?', $url );
		$base  = array_shift( $parts );
		parse_str( implode( '&', $parts ), $args );

		return add_query_arg( urlencode_deep( $args ), $base ) . $fragment;
	}

	/**
	 * A language's name in its own language, for a control the reader is choosing
	 * from — someone looking for Russian is looking for "Русский", not "Russian".
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	public static function name( $code ) {
		$code = sanitize_key( (string) $code );

		if ( self::engine_present() && function_exists( 'pll_the_languages' ) ) {
			foreach ( (array) pll_the_languages( array( 'raw' => 1 ) ) as $lang ) {
				if ( isset( $lang['slug'] ) && $lang['slug'] === $code ) {
					return isset( $lang['name'] ) ? (string) $lang['name'] : $code;
				}
			}
		}

		return $code;
	}

	/**
	 * Record which language a post is in.
	 *
	 * Used by the seeder. Without an engine there is nowhere to record it, and the
	 * caller is expected to have checked — see `Nera_SAW_Seeder::questions_language`,
	 * which refuses rather than creating posts whose language nothing can tell.
	 *
	 * @param int    $post_id Post to mark.
	 * @param string $code    Language code.
	 * @return bool Whether the language was recorded.
	 */
	public static function set_for_post( $post_id, $code ) {
		$post_id = (int) $post_id;
		$code    = sanitize_key( (string) $code );

		if ( $post_id < 1 || '' === $code || ! function_exists( 'pll_set_post_language' ) || ! self::has( $code ) ) {
			return false;
		}

		pll_set_post_language( $post_id, $code );

		return true;
	}

	/**
	 * The language a post is in, or an empty string when nothing knows.
	 *
	 * @param int $post_id Post to ask about.
	 * @return string
	 */
	public static function for_post( $post_id ) {
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			return '';
		}

		$code = pll_get_post_language( (int) $post_id, 'slug' );

		return is_string( $code ) ? $code : '';
	}
}
