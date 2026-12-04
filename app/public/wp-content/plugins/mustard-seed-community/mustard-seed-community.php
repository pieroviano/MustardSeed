<?php
/**
 * Plugin Name: Mustard Seed Community
 * Description: Front-end registration, login and post submission. Member posts are saved as "Pending" and published only after an editor approves them.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Text Domain: mustard-seed-community
 */

defined( 'ABSPATH' ) || exit;

final class Mustard_Seed_Community {

	const PAGE_LOGIN    = 'log-in';
	const PAGE_REGISTER = 'join';
	const PAGE_WRITE    = 'write-a-post';

	const MAX_TITLE   = 150;
	const MAX_CONTENT = 20000;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_forms' ) );

		add_shortcode( 'ms_login', array( __CLASS__, 'shortcode_login' ) );
		add_shortcode( 'ms_register', array( __CLASS__, 'shortcode_register' ) );
		add_shortcode( 'ms_submit_post', array( __CLASS__, 'shortcode_submit_post' ) );
		add_shortcode( 'ms_account_links', array( __CLASS__, 'shortcode_account_links' ) );

		add_filter( 'login_url', array( __CLASS__, 'filter_login_url' ), 10, 2 );
		add_filter( 'register_url', array( __CLASS__, 'filter_register_url' ) );

		add_filter( 'comment_form_defaults', array( __CLASS__, 'filter_comment_form' ) );

		// Members (no edit_posts capability) stay on the public site.
		add_filter( 'show_admin_bar', array( __CLASS__, 'filter_admin_bar' ) );
		add_action( 'admin_init', array( __CLASS__, 'block_admin_for_members' ) );
	}

	/* ------------------------------------------------------------------ */
	/* URLs                                                               */
	/* ------------------------------------------------------------------ */

	private static function page_url( $slug ) {
		$page = get_page_by_path( $slug );
		return $page ? get_permalink( $page ) : '';
	}

	public static function filter_login_url( $url, $redirect ) {
		// wp-admin keeps the standard login screen (auth_redirect runs in admin context).
		if ( is_admin() ) {
			return $url;
		}
		$front = self::page_url( self::PAGE_LOGIN );
		if ( ! $front ) {
			return $url;
		}
		return $redirect ? add_query_arg( 'redirect_to', rawurlencode( $redirect ), $front ) : $front;
	}

	public static function filter_register_url( $url ) {
		$front = self::page_url( self::PAGE_REGISTER );
		return $front ? $front : $url;
	}

	public static function filter_comment_form( $defaults ) {
		$defaults['title_reply']          = __( 'Leave a reply', 'mustard-seed-community' );
		$defaults['label_submit']         = __( 'Send reply', 'mustard-seed-community' );
		$defaults['comment_notes_after']  = '<p class="ms-reply-note">' . esc_html__( 'Replies are reviewed before they appear, to keep Mustard Seed a safe and kind place. Please don’t share personal details.', 'mustard-seed-community' ) . '</p>';
		$defaults['must_log_in']          = '<p class="must-log-in">' . sprintf(
			/* translators: 1: login url, 2: register url */
			__( 'Please <a href="%1$s">log in</a> or <a href="%2$s">join Mustard Seed</a> to leave a reply.', 'mustard-seed-community' ),
			esc_url( wp_login_url( get_permalink() ) ),
			esc_url( self::page_url( self::PAGE_REGISTER ) )
		) . '</p>';
		return $defaults;
	}

	public static function filter_admin_bar( $show ) {
		return current_user_can( 'edit_posts' ) ? $show : false;
	}

	public static function block_admin_for_members() {
		if ( wp_doing_ajax() || current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/** Only allow redirects to this site; default to home. */
	private static function safe_redirect_target( $raw ) {
		$raw = is_string( $raw ) ? wp_unslash( $raw ) : '';
		return wp_validate_redirect( $raw, home_url( '/' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Form handling (POST, then redirect)                                */
	/* ------------------------------------------------------------------ */

	public static function handle_forms() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['ms_action'] ) ) {
			return;
		}
		switch ( sanitize_key( $_POST['ms_action'] ) ) {
			case 'login':
				self::process_login();
				break;
			case 'register':
				self::process_register();
				break;
			case 'submit_post':
				self::process_submit_post();
				break;
		}
	}

	private static function back( $args ) {
		// Forms post to their own page, so wp_get_referer() (which ignores the current URL) can't be used.
		$fallback = get_permalink( get_queried_object_id() ) ?: home_url( '/' );
		$url      = remove_query_arg( array( 'ms_error', 'ms_done' ), wp_validate_redirect( wp_get_raw_referer(), $fallback ) );
		wp_safe_redirect( add_query_arg( $args, $url ) );
		exit;
	}

	private static function process_login() {
		if ( ! wp_verify_nonce( $_POST['ms_nonce'] ?? '', 'ms_login' ) ) {
			self::back( array( 'ms_error' => 'expired' ) );
		}
		$user = wp_signon(
			array(
				'user_login'    => sanitize_user( wp_unslash( $_POST['log'] ?? '' ) ),
				'user_password' => (string) wp_unslash( $_POST['pwd'] ?? '' ),
				'remember'      => ! empty( $_POST['rememberme'] ),
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			self::back( array( 'ms_error' => 'login' ) );
		}
		wp_safe_redirect( self::safe_redirect_target( $_POST['redirect_to'] ?? '' ) );
		exit;
	}

	private static function process_register() {
		if ( ! get_option( 'users_can_register' ) ) {
			self::back( array( 'ms_error' => 'closed' ) );
		}
		if ( ! wp_verify_nonce( $_POST['ms_nonce'] ?? '', 'ms_register' ) ) {
			self::back( array( 'ms_error' => 'expired' ) );
		}
		// Honeypot: real people leave this hidden field empty.
		if ( ! empty( $_POST['ms_website'] ) ) {
			self::back( array( 'ms_error' => 'invalid' ) );
		}

		$username = sanitize_user( wp_unslash( $_POST['username'] ?? '' ), true );
		$email    = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$pass     = (string) wp_unslash( $_POST['password'] ?? '' );
		$pass2    = (string) wp_unslash( $_POST['password2'] ?? '' );

		if ( '' === $username || ! validate_username( $username ) || strlen( $username ) > 60 ) {
			self::back( array( 'ms_error' => 'username' ) );
		}
		if ( username_exists( $username ) ) {
			self::back( array( 'ms_error' => 'username_taken' ) );
		}
		if ( ! is_email( $email ) ) {
			self::back( array( 'ms_error' => 'email' ) );
		}
		if ( email_exists( $email ) ) {
			self::back( array( 'ms_error' => 'email_taken' ) );
		}
		if ( strlen( $pass ) < 8 ) {
			self::back( array( 'ms_error' => 'password_short' ) );
		}
		if ( $pass !== $pass2 ) {
			self::back( array( 'ms_error' => 'password_match' ) );
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => $pass,
				'display_name' => $username,
				'nickname'     => $username,
				'role'         => get_option( 'default_role', 'subscriber' ),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			self::back( array( 'ms_error' => 'invalid' ) );
		}

		// Tell the admin a new member joined (no email to the user: they chose their own password).
		wp_new_user_notification( $user_id, null, 'admin' );

		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, false, is_ssl() );

		$write = self::page_url( self::PAGE_WRITE );
		wp_safe_redirect( add_query_arg( 'ms_done', 'welcome', $write ? $write : home_url( '/' ) ) );
		exit;
	}

	private static function allowed_categories() {
		return get_categories(
			array(
				'hide_empty' => false,
				'exclude'    => array( (int) get_option( 'default_category' ) ),
				'orderby'    => 'term_id',
			)
		);
	}

	private static function process_submit_post() {
		if ( ! is_user_logged_in() ) {
			self::back( array( 'ms_error' => 'not_logged_in' ) );
		}
		if ( ! wp_verify_nonce( $_POST['ms_nonce'] ?? '', 'ms_submit_post' ) ) {
			self::back( array( 'ms_error' => 'expired' ) );
		}

		$title   = sanitize_text_field( wp_unslash( $_POST['ms_title'] ?? '' ) );
		$content = sanitize_textarea_field( wp_unslash( $_POST['ms_content'] ?? '' ) );
		$cat_id  = absint( $_POST['ms_category'] ?? 0 );

		if ( '' === $title || mb_strlen( $title ) > self::MAX_TITLE ) {
			self::back( array( 'ms_error' => 'title' ) );
		}
		if ( mb_strlen( $content ) < 20 || mb_strlen( $content ) > self::MAX_CONTENT ) {
			self::back( array( 'ms_error' => 'content' ) );
		}
		if ( ! in_array( $cat_id, wp_list_pluck( self::allowed_categories(), 'term_id' ), true ) ) {
			self::back( array( 'ms_error' => 'category' ) );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'pending', // Never published directly: an editor must approve it.
				'post_title'    => $title,
				'post_content'  => self::text_to_blocks( $content ),
				'post_author'   => get_current_user_id(),
				'post_category' => array( $cat_id ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			self::back( array( 'ms_error' => 'invalid' ) );
		}

		self::notify_admin_of_post( $post_id );
		self::back( array( 'ms_done' => 'submitted' ) );
	}

	/** Plain text -> escaped paragraph blocks (blank line = new paragraph). */
	private static function text_to_blocks( $text ) {
		$paras = preg_split( '/\R{2,}/', trim( $text ) );
		$out   = array();
		foreach ( $paras as $p ) {
			$p = trim( $p );
			if ( '' === $p ) {
				continue;
			}
			$out[] = "<!-- wp:paragraph -->\n<p>" . nl2br( esc_html( $p ), false ) . "</p>\n<!-- /wp:paragraph -->";
		}
		return implode( "\n\n", $out );
	}

	private static function notify_admin_of_post( $post_id ) {
		$post   = get_post( $post_id );
		$author = get_userdata( $post->post_author );
		$cats   = wp_get_post_categories( $post_id, array( 'fields' => 'names' ) );
		$site   = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );

		$message  = sprintf( "A new post was submitted and is waiting for review.\n\n" );
		$message .= sprintf( "Title: %s\n", $post->post_title );
		$message .= sprintf( "Author: %s\n", $author ? $author->user_login : '' );
		$message .= sprintf( "Section: %s\n\n", implode( ', ', $cats ) );
		$message .= sprintf( "Review it: %s\n", admin_url( 'post.php?post=' . $post_id . '&action=edit' ) );
		$message .= sprintf( "All pending posts: %s\n", admin_url( 'edit.php?post_status=pending&post_type=post' ) );

		wp_mail( get_option( 'admin_email' ), sprintf( '[%s] New post to review: %s', $site, $post->post_title ), $message );
	}

	/* ------------------------------------------------------------------ */
	/* Shortcodes (views)                                                 */
	/* ------------------------------------------------------------------ */

	private static function messages() {
		return array(
			'expired'        => __( 'Your session expired. Please try again.', 'mustard-seed-community' ),
			'login'          => __( 'Incorrect username or password.', 'mustard-seed-community' ),
			'closed'         => __( 'Registration is currently closed.', 'mustard-seed-community' ),
			'invalid'        => __( 'Something went wrong. Please check the form and try again.', 'mustard-seed-community' ),
			'username'       => __( 'Please choose a valid username (letters, numbers, spaces and . - _ @ only).', 'mustard-seed-community' ),
			'username_taken' => __( 'That username is already taken.', 'mustard-seed-community' ),
			'email'          => __( 'Please enter a valid email address.', 'mustard-seed-community' ),
			'email_taken'    => __( 'An account with that email already exists. Try logging in.', 'mustard-seed-community' ),
			'password_short' => __( 'Your password must be at least 8 characters long.', 'mustard-seed-community' ),
			'password_match' => __( 'The two passwords do not match.', 'mustard-seed-community' ),
			'not_logged_in'  => __( 'Please log in first.', 'mustard-seed-community' ),
			'title'          => sprintf( __( 'Please add a title (up to %d characters).', 'mustard-seed-community' ), self::MAX_TITLE ),
			'content'        => __( 'Your post is too short (or too long). Please write at least a few sentences.', 'mustard-seed-community' ),
			'category'       => __( 'Please choose a blog section.', 'mustard-seed-community' ),
			'welcome'        => __( 'Welcome to Mustard Seed! Your account is ready.', 'mustard-seed-community' ),
			'submitted'      => __( 'Thank you! Your post was sent for review. It will appear on the blog once it has been approved.', 'mustard-seed-community' ),
		);
	}

	private static function notice() {
		$msgs = self::messages();
		$html = '';
		if ( isset( $_GET['ms_error'] ) && isset( $msgs[ sanitize_key( $_GET['ms_error'] ) ] ) ) {
			$html .= '<p class="ms-notice ms-notice--error" role="alert">' . esc_html( $msgs[ sanitize_key( $_GET['ms_error'] ) ] ) . '</p>';
		}
		if ( isset( $_GET['ms_done'] ) && isset( $msgs[ sanitize_key( $_GET['ms_done'] ) ] ) ) {
			$html .= '<p class="ms-notice ms-notice--success" role="status">' . esc_html( $msgs[ sanitize_key( $_GET['ms_done'] ) ] ) . '</p>';
		}
		return $html;
	}

	public static function shortcode_login() {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			return '<p>' . sprintf(
				/* translators: 1: username, 2: write url, 3: logout url */
				__( 'You are logged in as <strong>%1$s</strong>. <a href="%2$s">Write a post</a> or <a href="%3$s">log out</a>.', 'mustard-seed-community' ),
				esc_html( $user->user_login ),
				esc_url( self::page_url( self::PAGE_WRITE ) ),
				esc_url( wp_logout_url( home_url( '/' ) ) )
			) . '</p>';
		}

		$redirect = isset( $_GET['redirect_to'] ) ? self::safe_redirect_target( $_GET['redirect_to'] ) : self::page_url( self::PAGE_WRITE );

		ob_start();
		echo self::notice(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in notice().
		?>
		<form class="ms-form" method="post" action="">
			<p>
				<label for="ms-log"><?php esc_html_e( 'Username or email', 'mustard-seed-community' ); ?></label>
				<input type="text" id="ms-log" name="log" autocomplete="username" required>
			</p>
			<p>
				<label for="ms-pwd"><?php esc_html_e( 'Password', 'mustard-seed-community' ); ?></label>
				<input type="password" id="ms-pwd" name="pwd" autocomplete="current-password" required>
			</p>
			<p class="ms-check">
				<label><input type="checkbox" name="rememberme" value="1"> <?php esc_html_e( 'Remember me', 'mustard-seed-community' ); ?></label>
			</p>
			<input type="hidden" name="ms_action" value="login">
			<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect ); ?>">
			<?php wp_nonce_field( 'ms_login', 'ms_nonce' ); ?>
			<p><button type="submit" class="wp-element-button"><?php esc_html_e( 'Log in', 'mustard-seed-community' ); ?></button></p>
		</form>
		<p class="ms-form-links">
			<?php if ( get_option( 'users_can_register' ) ) : ?>
				<?php esc_html_e( 'New here?', 'mustard-seed-community' ); ?> <a href="<?php echo esc_url( self::page_url( self::PAGE_REGISTER ) ); ?>"><?php esc_html_e( 'Create an account', 'mustard-seed-community' ); ?></a> ·
			<?php endif; ?>
			<a href="<?php echo esc_url( wp_lostpassword_url() ); ?>"><?php esc_html_e( 'Forgot your password?', 'mustard-seed-community' ); ?></a>
		</p>
		<?php
		return ob_get_clean();
	}

	public static function shortcode_register() {
		if ( is_user_logged_in() ) {
			return '<p>' . sprintf(
				__( 'You already have an account. <a href="%s">Write a post</a>.', 'mustard-seed-community' ),
				esc_url( self::page_url( self::PAGE_WRITE ) )
			) . '</p>';
		}
		if ( ! get_option( 'users_can_register' ) ) {
			return '<p>' . esc_html( self::messages()['closed'] ) . '</p>';
		}

		ob_start();
		echo self::notice(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in notice().
		?>
		<form class="ms-form" method="post" action="">
			<p>
				<label for="ms-username"><?php esc_html_e( 'Username', 'mustard-seed-community' ); ?></label>
				<input type="text" id="ms-username" name="username" maxlength="60" autocomplete="username" required>
				<small><?php esc_html_e( 'This name is shown on your posts and replies. Avoid using your full real name.', 'mustard-seed-community' ); ?></small>
			</p>
			<p>
				<label for="ms-email"><?php esc_html_e( 'Email', 'mustard-seed-community' ); ?></label>
				<input type="email" id="ms-email" name="email" autocomplete="email" required>
				<small><?php esc_html_e( 'Never shown publicly.', 'mustard-seed-community' ); ?></small>
			</p>
			<p>
				<label for="ms-password"><?php esc_html_e( 'Password (at least 8 characters)', 'mustard-seed-community' ); ?></label>
				<input type="password" id="ms-password" name="password" minlength="8" autocomplete="new-password" required>
			</p>
			<p>
				<label for="ms-password2"><?php esc_html_e( 'Repeat password', 'mustard-seed-community' ); ?></label>
				<input type="password" id="ms-password2" name="password2" minlength="8" autocomplete="new-password" required>
			</p>
			<p class="ms-hp" aria-hidden="true">
				<label for="ms-website">Website</label>
				<input type="text" id="ms-website" name="ms_website" tabindex="-1" autocomplete="off">
			</p>
			<input type="hidden" name="ms_action" value="register">
			<?php wp_nonce_field( 'ms_register', 'ms_nonce' ); ?>
			<p><button type="submit" class="wp-element-button"><?php esc_html_e( 'Create my account', 'mustard-seed-community' ); ?></button></p>
		</form>
		<p class="ms-form-links">
			<?php esc_html_e( 'Already a member?', 'mustard-seed-community' ); ?> <a href="<?php echo esc_url( self::page_url( self::PAGE_LOGIN ) ); ?>"><?php esc_html_e( 'Log in', 'mustard-seed-community' ); ?></a>
		</p>
		<?php
		return ob_get_clean();
	}

	public static function shortcode_submit_post() {
		if ( ! is_user_logged_in() ) {
			return self::notice() . '<p>' . sprintf(
				__( 'Please <a href="%1$s">log in</a> or <a href="%2$s">create an account</a> to share a post.', 'mustard-seed-community' ),
				esc_url( wp_login_url( get_permalink() ) ),
				esc_url( self::page_url( self::PAGE_REGISTER ) )
			) . '</p>';
		}

		$cats = self::allowed_categories();

		ob_start();
		echo self::notice(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in notice().
		?>
		<form class="ms-form" method="post" action="">
			<p>
				<label for="ms-category"><?php esc_html_e( 'Blog section', 'mustard-seed-community' ); ?></label>
				<select id="ms-category" name="ms_category" required>
					<option value=""><?php esc_html_e( 'Choose a section…', 'mustard-seed-community' ); ?></option>
					<?php foreach ( $cats as $cat ) : ?>
						<option value="<?php echo esc_attr( $cat->term_id ); ?>"><?php echo esc_html( $cat->name ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p>
				<label for="ms-title"><?php esc_html_e( 'Title', 'mustard-seed-community' ); ?></label>
				<input type="text" id="ms-title" name="ms_title" maxlength="<?php echo (int) self::MAX_TITLE; ?>" required>
			</p>
			<p>
				<label for="ms-content"><?php esc_html_e( 'Your post', 'mustard-seed-community' ); ?></label>
				<textarea id="ms-content" name="ms_content" rows="12" maxlength="<?php echo (int) self::MAX_CONTENT; ?>" required></textarea>
				<small><?php esc_html_e( 'Leave an empty line between paragraphs. Please be kind and do not share personal details.', 'mustard-seed-community' ); ?></small>
			</p>
			<input type="hidden" name="ms_action" value="submit_post">
			<?php wp_nonce_field( 'ms_submit_post', 'ms_nonce' ); ?>
			<p><button type="submit" class="wp-element-button"><?php esc_html_e( 'Send for review', 'mustard-seed-community' ); ?></button></p>
		</form>
		<?php
		echo self::my_posts(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in my_posts().
		return ob_get_clean();
	}

	private static function my_posts() {
		$posts = get_posts(
			array(
				'author'      => get_current_user_id(),
				'post_status' => array( 'pending', 'publish' ),
				'numberposts' => 20,
			)
		);
		if ( ! $posts ) {
			return '';
		}
		$html = '<h2>' . esc_html__( 'Your posts', 'mustard-seed-community' ) . '</h2><ul class="ms-my-posts">';
		foreach ( $posts as $p ) {
			if ( 'publish' === $p->post_status ) {
				$html .= '<li><a href="' . esc_url( get_permalink( $p ) ) . '">' . esc_html( get_the_title( $p ) ) . '</a> <span class="ms-status ms-status--publish">' . esc_html__( 'Published', 'mustard-seed-community' ) . '</span></li>';
			} else {
				$html .= '<li>' . esc_html( get_the_title( $p ) ) . ' <span class="ms-status ms-status--pending">' . esc_html__( 'Waiting for review', 'mustard-seed-community' ) . '</span></li>';
			}
		}
		return $html . '</ul>';
	}

	public static function shortcode_account_links() {
		if ( is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$links = array(
				'<span class="ms-hello">' . sprintf( esc_html__( 'Hi, %s', 'mustard-seed-community' ), esc_html( $user->user_login ) ) . '</span>',
				'<a href="' . esc_url( self::page_url( self::PAGE_WRITE ) ) . '">' . esc_html__( 'Write a post', 'mustard-seed-community' ) . '</a>',
				'<a href="' . esc_url( wp_logout_url( home_url( '/' ) ) ) . '">' . esc_html__( 'Log out', 'mustard-seed-community' ) . '</a>',
			);
		} else {
			$links = array(
				'<a href="' . esc_url( self::page_url( self::PAGE_LOGIN ) ) . '">' . esc_html__( 'Log in', 'mustard-seed-community' ) . '</a>',
			);
			if ( get_option( 'users_can_register' ) ) {
				$links[] = '<a class="ms-join" href="' . esc_url( self::page_url( self::PAGE_REGISTER ) ) . '">' . esc_html__( 'Join', 'mustard-seed-community' ) . '</a>';
			}
		}
		return '<div class="ms-account">' . implode( ' ', $links ) . '</div>';
	}
}

Mustard_Seed_Community::init();
