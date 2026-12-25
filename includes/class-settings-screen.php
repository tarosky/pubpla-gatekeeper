<?php
/**
 * 設定画面
 *
 * @package PubPla_Gatekeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * 設定画面
 *
 * 単一サイトでは「設定」の下に置き、Settings API（options.php）で保存する。
 * マルチサイトでは設定がネットワーク共通なので、ネットワーク管理の「設定」の下に置く。
 * options.php はサイトのオプションしか保存しないので、保存だけ network_admin_edit_{action} で受ける。
 * どちらも表示は同じ（do_settings_sections）で、サニタイズは register_setting() のものが効く。
 */
class PubPla_Gatekeeper_Settings_Screen {

	/**
	 * 画面のスラッグ
	 */
	const PAGE = 'pubpla-gatekeeper';

	/**
	 * ネットワーク管理での保存の action（edit.php?action=...）
	 */
	const NETWORK_ACTION = 'pubpla_gatekeeper_settings';

	/**
	 * フックを登録する
	 */
	public static function register() {
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( __CLASS__, 'add_network_page' ) );
			add_action( 'network_admin_edit_' . self::NETWORK_ACTION, array( __CLASS__, 'save_network' ) );
			add_filter( 'network_admin_plugin_action_links_' . plugin_basename( PUBPLA_GATEKEEPER_FILE ), array( __CLASS__, 'action_links' ) );
		} else {
			add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( PUBPLA_GATEKEEPER_FILE ), array( __CLASS__, 'action_links' ) );
			// コアの option_update_filter()（優先度 10。admin-filters.php はプラグインより後に読み込まれる）が
			// register_setting() のグループを足した後に除く。
			add_filter( 'allowed_options', array( __CLASS__, 'allowed_options' ), 20 );
		}
		add_action( 'admin_init', array( __CLASS__, 'add_fields' ) );
	}

	/**
	 * 画面を変更できる権限
	 *
	 * @return string
	 */
	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * 画面の URL
	 *
	 * @return string
	 */
	public static function url() {
		return is_multisite() ? network_admin_url( 'settings.php?page=' . self::PAGE ) : admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * 単一サイトのメニュー
	 */
	public static function add_page() {
		add_options_page( 'PubPla Gatekeeper', 'PubPla Gatekeeper', self::capability(), self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * ネットワーク管理のメニュー
	 */
	public static function add_network_page() {
		add_submenu_page( 'settings.php', 'PubPla Gatekeeper', 'PubPla Gatekeeper', self::capability(), self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * プラグイン一覧に「設定」のリンクを足す
	 *
	 * @param string[] $links リンク
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( current_user_can( self::capability() ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'pubpla-gatekeeper' ) ) );
		}
		return $links;
	}

	/**
	 * 画面の構成
	 *
	 * セクションごとに、機能のオン・オフ（feature）と数値（number）を並べる。
	 * effective は、フィルターなどを通した後の、実際に使われる値を返す。
	 *
	 * @return array<string, array{title: string, description: string, fields: array<int, array<string, mixed>>}>
	 */
	public static function sections() {
		return array(
			'post_password'         => array(
				'title'       => __( 'Post password form', 'pubpla-gatekeeper' ),
				'description' => __( 'Password-protected posts send the password to the REST API instead of wp-login.php, so the form works when wp-login.php is behind Basic authentication.', 'pubpla-gatekeeper' ),
				'fields'      => array(
					array(
						'type'  => 'feature',
						'key'   => 'post_password',
						'label' => __( 'Use the REST API for the post password form', 'pubpla-gatekeeper' ),
					),
				),
			),
			'lockout'               => array(
				'title'       => __( 'Login lockout', 'pubpla-gatekeeper' ),
				'description' => __( 'Failed logins are counted per account. After too many, the account is locked for a while and its owner gets a link by email. Login errors are the same for unknown and real accounts.', 'pubpla-gatekeeper' ),
				'fields'      => array(
					array(
						'type'  => 'feature',
						'key'   => 'lockout',
						'label' => __( 'Lock accounts after failed logins', 'pubpla-gatekeeper' ),
					),
				),
			),
			'two_factor'            => array(
				'title'       => __( 'Two-factor authentication', 'pubpla-gatekeeper' ),
				'description' => __( 'Users at or above the tier must log in with two-factor authentication (the Two Factor plugin). Users who have not set up a method get codes by email, so check that this site can send mail before turning this on.', 'pubpla-gatekeeper' ),
				'fields'      => array(
					array(
						'type'  => 'feature',
						'key'   => 'two_factor',
						'label' => __( 'Require two-factor authentication', 'pubpla-gatekeeper' ),
					),
					array(
						'type'      => 'number',
						'key'       => 'two_factor_min_tier',
						'label'     => __( 'Required for', 'pubpla-gatekeeper' ),
						'choices'   => self::tier_choices( 'min', PubPla_Gatekeeper_Tier::T0 ),
						'effective' => array( 'PubPla_Gatekeeper_Two_Factor', 'min_tier' ),
					),
				),
			),
			'application_passwords' => array(
				'title'       => __( 'Application passwords', 'pubpla-gatekeeper' ),
				'description' => __( 'Application passwords skip two-factor authentication and the login lockout. Users above the tier cannot use or create them; integrations that need a strong role use an integration account.', 'pubpla-gatekeeper' ),
				'fields'      => array(
					array(
						'type'  => 'feature',
						'key'   => 'application_passwords',
						'label' => __( 'Refuse application passwords above the tier', 'pubpla-gatekeeper' ),
					),
					array(
						'type'      => 'number',
						'key'       => 'application_passwords_max_tier',
						'label'     => __( 'Allowed for', 'pubpla-gatekeeper' ),
						'choices'   => self::tier_choices( 'max', -1 ),
						'effective' => array( 'PubPla_Gatekeeper_Application_Passwords', 'max_tier' ),
					),
					array(
						'type'        => 'number',
						'key'         => 'application_password_expire_days',
						'label'       => __( 'Delete unused ones after', 'pubpla-gatekeeper' ),
						'unit'        => __( 'days', 'pubpla-gatekeeper' ),
						'description' => __( 'Counted from the last use, or from when it was created. Runs every day while the feature above is on. 0 keeps them.', 'pubpla-gatekeeper' ),
						'effective'   => array( 'PubPla_Gatekeeper_Application_Password_Notices', 'expire_days' ),
					),
					array(
						'type'  => 'feature',
						'key'   => 'disable_application_passwords',
						'title' => __( 'Turn off for everyone', 'pubpla-gatekeeper' ),
						'label' => __( 'Turn off application passwords for everyone, including integration accounts', 'pubpla-gatekeeper' ),
					),
				),
			),
			'dormant_users'         => array(
				'title'       => __( 'Dormant users', 'pubpla-gatekeeper' ),
				'description' => __( 'Accounts at or above the tier that nobody has used for a long time get a warning mail, are paused, and later lose their roles. Paused users can come back with a link sent by email. Accounts that use application passwords are not paused.', 'pubpla-gatekeeper' ),
				'fields'      => array(
					array(
						'type'  => 'feature',
						'key'   => 'dormant_users',
						'label' => __( 'Pause and demote dormant users', 'pubpla-gatekeeper' ),
					),
					array(
						'type'      => 'number',
						'key'       => 'dormant_min_tier',
						'label'     => __( 'Applies to', 'pubpla-gatekeeper' ),
						'choices'   => self::tier_choices( 'min', PubPla_Gatekeeper_Tier::T1 ),
						'effective' => array( 'PubPla_Gatekeeper_Dormant_Users', 'min_tier' ),
					),
					array(
						'type'        => 'number',
						'key'         => 'dormant_days',
						'label'       => __( 'Pause after', 'pubpla-gatekeeper' ),
						'unit'        => __( 'days without activity', 'pubpla-gatekeeper' ),
						'description' => __( 'Activity is counted from when the feature is first turned on.', 'pubpla-gatekeeper' ),
						'effective'   => array( 'PubPla_Gatekeeper_Dormant_Users', 'dormant_days' ),
					),
					array(
						'type'        => 'number',
						'key'         => 'dormant_warning_days',
						'label'       => __( 'Warn', 'pubpla-gatekeeper' ),
						'unit'        => __( 'days before the pause', 'pubpla-gatekeeper' ),
						'description' => __( 'Nobody is paused until this many days after the warning, so turning the feature on never pauses anyone at once. Must be shorter than the period above.', 'pubpla-gatekeeper' ),
						'effective'   => array( 'PubPla_Gatekeeper_Dormant_Users', 'warning_days' ),
					),
					array(
						'type'        => 'number',
						'key'         => 'dormant_demote_days',
						'label'       => __( 'Demote', 'pubpla-gatekeeper' ),
						'unit'        => __( 'days after the pause', 'pubpla-gatekeeper' ),
						'description' => __( 'Removes roles and super admin status, and deletes application passwords. 0 never demotes.', 'pubpla-gatekeeper' ),
						'effective'   => array( 'PubPla_Gatekeeper_Dormant_Users', 'demote_days' ),
					),
				),
			),
		);
	}

	/**
	 * 段階の選択肢
	 *
	 * @param string $direction min（これ以上）または max（これ以下）
	 * @param int    $from      最小の値
	 * @return array<int, string>
	 */
	public static function tier_choices( $direction, $from ) {
		$names   = array(
			-1                         => __( 'Integration accounts only', 'pubpla-gatekeeper' ),
			PubPla_Gatekeeper_Tier::T0 => __( 'T0 (subscribers)', 'pubpla-gatekeeper' ),
			PubPla_Gatekeeper_Tier::T1 => __( 'T1 (authors and contributors)', 'pubpla-gatekeeper' ),
			PubPla_Gatekeeper_Tier::T2 => __( 'T2 (editors)', 'pubpla-gatekeeper' ),
			PubPla_Gatekeeper_Tier::T3 => __( 'T3 (administrators)', 'pubpla-gatekeeper' ),
			PubPla_Gatekeeper_Tier::T4 => __( 'T4 (users who can install plugins, super admins)', 'pubpla-gatekeeper' ),
		);
		$choices = array();
		foreach ( $names as $tier => $name ) {
			if ( $tier < $from ) {
				continue;
			}
			if ( $tier < 0 ) {
				$choices[ $tier ] = $name;
			} elseif ( 'min' === $direction ) {
				/* translators: %s: tier name */
				$choices[ $tier ] = sprintf( __( '%s and above', 'pubpla-gatekeeper' ), $name );
			} else {
				/* translators: %s: tier name */
				$choices[ $tier ] = sprintf( __( 'Up to %s', 'pubpla-gatekeeper' ), $name );
			}
		}
		return $choices;
	}

	/**
	 * セクションと項目を Settings API に登録する
	 */
	public static function add_fields() {
		foreach ( self::sections() as $id => $section ) {
			add_settings_section(
				'pubpla_gatekeeper_' . $id,
				$section['title'],
				function () use ( $id, $section ) {
					printf( '<p>%s</p>', esc_html( $section['description'] ) );
					self::render_status( $id );
				},
				self::PAGE
			);
			foreach ( $section['fields'] as $field ) {
				$name = 'feature' === $field['type'] ? PubPla_Gatekeeper_Settings::option_name( $field['key'] ) : PubPla_Gatekeeper_Settings::number_option_name( $field['key'] );
				add_settings_field(
					$name,
					self::field_title( $field ),
					array( __CLASS__, 'feature' === $field['type'] ? 'render_feature' : 'render_number' ),
					self::PAGE,
					'pubpla_gatekeeper_' . $id,
					array_merge( $field, array( 'label_for' => $name ) )
				);
			}
		}
	}

	/**
	 * 項目の見出し
	 *
	 * 機能は「有効」、数値は label。title があればそれを使う。
	 *
	 * @param array<string, mixed> $field 項目
	 * @return string
	 */
	private static function field_title( $field ) {
		if ( isset( $field['title'] ) ) {
			return (string) $field['title'];
		}
		return 'feature' === $field['type'] ? __( 'Enabled', 'pubpla-gatekeeper' ) : (string) $field['label'];
	}

	/**
	 * 画面を表示する
	 */
	public static function render() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$action = is_multisite() ? network_admin_url( 'edit.php?action=' . self::NETWORK_ACTION ) : admin_url( 'options.php' );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php
			if ( is_multisite() ) {
				// options-general.php の配下でなければ、保存の結果は自分で出す。
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示だけ。
				if ( isset( $_GET['updated'] ) ) {
					wp_admin_notice(
						esc_html__( 'Settings saved.', 'pubpla-gatekeeper' ),
						array(
							'type'        => 'success',
							'dismissible' => true,
						)
					);
				}
				printf( '<p>%s</p>', esc_html__( 'These settings apply to every site in the network.', 'pubpla-gatekeeper' ) );
				if ( ! is_main_network() ) {
					// ユーザーはネットワークをまたいで共通なので、毎日の処理はメインネットワークで1回だけ動く。
					wp_admin_notice(
						esc_html__( 'The daily jobs (the dormant user check and the deletion of unused application passwords) run only on the main network and use its settings. The settings here apply to logins on this network.', 'pubpla-gatekeeper' ),
						array(
							'type'               => 'info',
							'additional_classes' => array( 'inline' ),
						)
					);
				}
			}
			?>
			<form method="post" action="<?php echo esc_url( $action ); ?>">
				<?php
				settings_fields( PubPla_Gatekeeper_Settings::GROUP );
				do_settings_sections( self::PAGE );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * 機能のオン・オフ
	 *
	 * @param array<string, mixed> $field 項目
	 */
	public static function render_feature( $field ) {
		$feature = (string) $field['key'];
		$name    = PubPla_Gatekeeper_Settings::option_name( $feature );
		$fixed   = 'constant' === PubPla_Gatekeeper_Settings::feature_source( $feature );
		$value   = PubPla_Gatekeeper_Settings::feature_value( $feature );
		printf(
			'<label><input type="checkbox" id="%1$s" name="%1$s" value="1" %2$s %3$s /> %4$s</label>',
			esc_attr( $name ),
			checked( $value, true, false ),
			disabled( $fixed, true, false ),
			esc_html( (string) $field['label'] )
		);
		if ( $fixed ) {
			printf(
				'<p class="description">%s</p>',
				sprintf(
					/* translators: %s: constant name */
					esc_html__( 'Fixed by %s in wp-config.php.', 'pubpla-gatekeeper' ),
					'<code>' . esc_html( PubPla_Gatekeeper_Settings::constant_name( $feature ) ) . '</code>'
				)
			);
		}
		$effective = PubPla_Gatekeeper_Settings::is_enabled( $feature );
		if ( $effective !== $value ) {
			printf(
				'<p class="description">%s</p>',
				sprintf(
					/* translators: %s: filter name */
					esc_html( $effective ? __( 'On for this site: the %s filter changes it.', 'pubpla-gatekeeper' ) : __( 'Off for this site: the %s filter changes it.', 'pubpla-gatekeeper' ) ),
					'<code>pubpla_gatekeeper_feature_enabled</code>'
				)
			);
		}
	}

	/**
	 * 数値（段階は選択肢、日数は入力欄）
	 *
	 * @param array<string, mixed> $field 項目
	 */
	public static function render_number( $field ) {
		$key     = (string) $field['key'];
		$name    = PubPla_Gatekeeper_Settings::number_option_name( $key );
		$value   = PubPla_Gatekeeper_Settings::number( $key );
		$numbers = PubPla_Gatekeeper_Settings::numbers();
		if ( ! empty( $field['choices'] ) ) {
			printf( '<select id="%1$s" name="%1$s">', esc_attr( $name ) );
			foreach ( (array) $field['choices'] as $choice => $label ) {
				printf( '<option value="%d" %s>%s</option>', (int) $choice, selected( $value, (int) $choice, false ), esc_html( $label ) );
			}
			echo '</select>';
		} else {
			$max = $numbers[ $key ]['max'];
			printf(
				'<input type="number" class="small-text" id="%1$s" name="%1$s" value="%2$d" min="%3$d" %4$s step="1" required /> %5$s',
				esc_attr( $name ),
				(int) $value,
				(int) $numbers[ $key ]['min'],
				null === $max ? '' : sprintf( 'max="%d"', (int) $max ),
				esc_html( isset( $field['unit'] ) ? (string) $field['unit'] : '' )
			);
		}
		if ( ! empty( $field['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $field['description'] ) );
		}
		$effective = is_callable( $field['effective'] ) ? (int) call_user_func( $field['effective'] ) : $value;
		if ( $effective !== $value ) {
			$shown = isset( $field['choices'][ $effective ] ) ? $field['choices'][ $effective ] : (string) $effective;
			printf(
				'<p class="description">%s</p>',
				sprintf(
					/* translators: 1: value in effect, 2: filter name */
					esc_html__( 'In effect: %1$s (changed by the %2$s filter or limited by the other settings).', 'pubpla-gatekeeper' ),
					'<strong>' . esc_html( $shown ) . '</strong>',
					'<code>' . esc_html( $name ) . '</code>'
				)
			);
		}
	}

	/**
	 * 機能をオンにする前に知っておくこと
	 *
	 * 止めはしない。オンにして困ることを、オンにする前に見えるようにする。
	 *
	 * @param string $section セクション
	 */
	public static function render_status( $section ) {
		$messages = array();
		switch ( $section ) {
			case 'two_factor':
				if ( ! PubPla_Gatekeeper_Two_Factor::available() ) {
					$messages[] = sprintf(
						/* translators: %s: version number */
						__( 'The Two Factor plugin (version %s or later) is not active. Nothing is required until it is.', 'pubpla-gatekeeper' ),
						PubPla_Gatekeeper_Two_Factor::MIN_VERSION
					);
				}
				break;
			case 'application_passwords':
				// 選んだ段階で誰が止まるかを、保存する前に読めるように、段階ごとの人数を出す。
				$tiers = PubPla_Gatekeeper_Application_Password_Notices::holder_tiers();
				if ( $tiers ) {
					$counts = array();
					foreach ( $tiers as $tier => $count ) {
						$counts[] = sprintf( '%s: %d', PubPla_Gatekeeper_Tier::label( $tier ), $count );
					}
					$messages[] = sprintf(
						/* translators: %s: counts per tier, such as "T1: 2, T3: 1" */
						__( 'Users with application passwords, by tier (integration accounts not included): %s. With the feature on, the ones above the allowed tier stop working; move their integrations to integration accounts first.', 'pubpla-gatekeeper' ),
						implode( ', ', $counts )
					);
				}
				break;
			case 'dormant_users':
				if ( ! PubPla_Gatekeeper_Dormant_Users::enabled() ) {
					$messages[] = __( 'Before turning this on, check which accounts would be affected with: wp pubpla-gatekeeper dormant list', 'pubpla-gatekeeper' );
				}
				break;
		}
		foreach ( $messages as $message ) {
			wp_admin_notice(
				esc_html( $message ),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
		}
	}

	/**
	 * 単一サイトで、定数で固定された機能を保存の対象から外す
	 *
	 * 無効にしたチェックボックスは送信されないので、外さないと options.php が「オフ」として保存する。
	 *
	 * @param array<string, string[]> $allowed グループごとのオプション
	 * @return array<string, string[]>
	 */
	public static function allowed_options( $allowed ) {
		if ( isset( $allowed[ PubPla_Gatekeeper_Settings::GROUP ] ) ) {
			$allowed[ PubPla_Gatekeeper_Settings::GROUP ] = array_values( array_diff( $allowed[ PubPla_Gatekeeper_Settings::GROUP ], self::fixed_options() ) );
		}
		return $allowed;
	}

	/**
	 * 定数で固定された機能のオプション名
	 *
	 * @return string[]
	 */
	public static function fixed_options() {
		$fixed = array();
		foreach ( array_keys( PubPla_Gatekeeper_Settings::defaults() ) as $feature ) {
			if ( 'constant' === PubPla_Gatekeeper_Settings::feature_source( $feature ) ) {
				$fixed[] = PubPla_Gatekeeper_Settings::option_name( $feature );
			}
		}
		return $fixed;
	}

	/**
	 * 保存するオプション名（定数で固定されたものを除く）
	 *
	 * @return string[]
	 */
	public static function options() {
		$options = array();
		foreach ( array_keys( PubPla_Gatekeeper_Settings::defaults() ) as $feature ) {
			$options[] = PubPla_Gatekeeper_Settings::option_name( $feature );
		}
		foreach ( array_keys( PubPla_Gatekeeper_Settings::numbers() ) as $key ) {
			$options[] = PubPla_Gatekeeper_Settings::number_option_name( $key );
		}
		return array_values( array_diff( $options, self::fixed_options() ) );
	}

	/**
	 * 送られた値を保存する
	 *
	 * @param array<string, mixed> $input 送られた値（wp_unslash 済み）
	 */
	public static function save( $input ) {
		foreach ( self::options() as $option ) {
			update_site_option( $option, isset( $input[ $option ] ) ? $input[ $option ] : null );
		}
	}

	/**
	 * ネットワーク管理での保存
	 *
	 * options.php と同じく、送られてこなかったチェックボックスはオフとして保存する。
	 * 値は update_site_option() の中で、register_setting() のサニタイズを通る。
	 */
	public static function save_network() {
		check_admin_referer( PubPla_Gatekeeper_Settings::GROUP . '-options' );
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'pubpla-gatekeeper' ), 403 );
		}
		$input = array();
		foreach ( self::options() as $option ) {
			if ( isset( $_POST[ $option ] ) ) {
				$input[ $option ] = sanitize_text_field( wp_unslash( $_POST[ $option ] ) );
			}
		}
		self::save( $input );
		wp_safe_redirect( add_query_arg( 'updated', 'true', self::url() ) );
		exit;
	}
}
