<?php
/**
 * Plugin Name: AnyPress shop
 * Description: The shop's block styles (sketch panels, tick lists, size table) and two small shortcodes for the plan pages (the size switcher and the way back to the plans), and the AnyPress logo and support address in AnyPress Host's emails. Installed by the shop's `design` step.
 * Version: 1.4.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block styles in the anypress.io look. Owners pick them in the editor's Styles panel like any other.
 */
add_action(
	'init',
	static function () {
		$ink   = 'var(--wp--preset--color--main)';
		$honey = 'var(--wp--preset--color--primary-alt)';
		$rose  = 'var(--wp--preset--color--rose,#ee2f5e)';
		foreach ( array( 'core/group', 'core/column', 'core/image' ) as $block ) {
			$sel = 'core/image' === $block ? '.wp-block-image.is-style-sketch img' : '.is-style-sketch';
			register_block_style(
				$block,
				array(
					'name'         => 'sketch',
					'label'        => __( 'Sketch panel', 'anypress-shop' ),
					'inline_style' => "$sel{border:1.5px solid $ink;border-radius:18px;box-shadow:8px 8px 0 $honey}",
				)
			);
			$sel = 'core/image' === $block ? '.wp-block-image.is-style-sketch-rose img' : '.is-style-sketch-rose';
			register_block_style(
				$block,
				array(
					'name'         => 'sketch-rose',
					'label'        => __( 'Sketch panel, rose', 'anypress-shop' ),
					'inline_style' => "$sel{border:1.5px solid $ink;border-radius:18px;box-shadow:8px 8px 0 $rose}",
				)
			);
		}
		register_block_style(
			'core/group',
			array(
				'name'         => 'card-line',
				'label'        => __( 'Card with a thin line', 'anypress-shop' ),
				'inline_style' => '.is-style-card-line{border:1px solid var(--wp--preset--color--border-light);border-radius:16px;background:var(--wp--preset--color--base)}',
			)
		);
		register_block_style(
			'core/list',
			array(
				'name'         => 'ticks',
				'label'        => __( 'Ticks', 'anypress-shop' ),
				'inline_style' => '.wp-block-list.is-style-ticks{list-style:none;padding-inline-start:0}.wp-block-list.is-style-ticks>li{position:relative;padding-inline-start:1.7em;margin-block:.35em}.wp-block-list.is-style-ticks>li::before{content:"";position:absolute;inset-inline-start:0;top:.3em;width:1.05em;height:1.05em;border-radius:50%;background:var(--wp--preset--color--tick-green,#17703d) url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 16 16%27%3E%3Cpath d=%27M4 8.5l2.6 2.5L12 5.5%27 fill=%27none%27 stroke=%27white%27 stroke-width=%272%27 stroke-linecap=%27round%27 stroke-linejoin=%27round%27/%3E%3C/svg%3E") center/80% no-repeat}',
			)
		);
		register_block_style(
			'core/paragraph',
			array(
				'name'         => 'hand',
				'label'        => __( 'Handwritten note', 'anypress-shop' ),
				'inline_style' => '.is-style-hand{font-family:var(--wp--preset--font-family--caveat),cursive;font-weight:700;font-size:1.55rem;line-height:1.1;color:var(--wp--preset--color--primary)}',
			)
		);
		register_block_style(
			'core/table',
			array(
				'name'         => 'compare',
				'label'        => __( 'Size table', 'anypress-shop' ),
				'inline_style' => '.wp-block-table.is-style-compare table{border-collapse:separate;border-spacing:0;border:1.5px solid var(--wp--preset--color--main);border-radius:16px;overflow:hidden;background:var(--wp--preset--color--base)}.wp-block-table.is-style-compare th,.wp-block-table.is-style-compare td{border:0;border-bottom:1px solid var(--wp--preset--color--border-light);padding:.8em 1em;text-align:start}.wp-block-table.is-style-compare tr:last-child td{border-bottom:0}.wp-block-table.is-style-compare thead th{background:var(--wp--preset--color--main);color:var(--wp--preset--color--base);font-weight:800}.wp-block-table.is-style-compare tbody td:first-child{color:var(--wp--preset--color--secondary)}.wp-block-table.is-style-compare td strong{font-size:1.15em}',
			)
		);
	}
);

/**
 * A plan's page is one size of one kind of site (website-small, online-store-large...). Lists the sizes of the same
 * kind, so visitors can switch without going back to the plans.
 */
function anypress_shop_sibling_sizes() {
	$post = get_post();
	if ( ! $post || 'fluent-products' !== $post->post_type || ! preg_match( '/^(.+)-(small|medium|large)$/', $post->post_name, $m ) ) {
		return array();
	}
	$sizes = (array) get_option( 'anypress_shop_sizes', array() );
	$out   = array();
	foreach ( array( 'small', 'medium', 'large' ) as $size ) {
		$sibling = get_page_by_path( $m[1] . '-' . $size, OBJECT, 'fluent-products' );
		if ( $sibling && 'publish' === $sibling->post_status ) {
			$out[ $size ] = array(
				'url'     => get_permalink( $sibling ),
				'label'   => $sizes[ $size ]['name'] ?? ucfirst( $size ),
				'note'    => $sizes[ $size ]['short'] ?? '',
				'current' => $sibling->ID === $post->ID,
			);
		}
	}
	return array( 'kind' => $m[1], 'sizes' => $out );
}

add_shortcode(
	'anypress_sizes',
	static function () {
		$found = anypress_shop_sibling_sizes();
		if ( empty( $found['sizes'] ) ) {
			return '';
		}
		$html = '<nav class="anypress-sizes" aria-label="' . esc_attr__( 'Sizes', 'anypress-shop' ) . '"><div class="anypress-sizes__label">' . esc_html__( 'Size', 'anypress-shop' ) . '</div><ul>';
		foreach ( $found['sizes'] as $size ) {
			$html .= '<li><a href="' . esc_url( $size['url'] ) . '"' . ( $size['current'] ? ' aria-current="page"' : '' ) . '><strong>' . esc_html( $size['label'] ) . '</strong><span>' . esc_html( $size['note'] ) . '</span></a></li>';
		}
		return $html . '</ul></nav>';
	}
);

add_shortcode(
	'anypress_crumbs',
	static function () {
		$post = get_post();
		if ( ! $post ) {
			return '';
		}
		$plans = (int) get_option( 'anypress_shop_plans_page' );
		$found = anypress_shop_sibling_sizes();
		$kinds = (array) get_option( 'anypress_shop_kinds', array() );
		$html  = '<nav class="anypress-crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'anypress-shop' ) . '"><a href="' . esc_url( $plans ? get_permalink( $plans ) : home_url( '/' ) ) . '">' . esc_html__( 'Plans', 'anypress-shop' ) . '</a>';
		if ( ! empty( $found['kind'] ) && isset( $kinds[ $found['kind'] ] ) ) {
			$html .= '<span aria-hidden="true">/</span><a href="' . esc_url( ( $plans ? get_permalink( $plans ) : home_url( '/' ) ) . '#' . $kinds[ $found['kind'] ]['id'] ) . '">' . esc_html( $kinds[ $found['kind'] ]['name'] ) . '</a>';
		}
		return $html . '</nav>';
	}
);

/**
 * The promises under the Buy button. A plan's are about the subscription; anything else (the email pack) gets its own.
 */
add_shortcode(
	'anypress_promises',
	static function () {
		$plan  = ! empty( anypress_shop_sibling_sizes()['sizes'] );
		$brand = (array) get_option( 'anypress_shop_brand', array() );
		$items = $plan
			? ( $brand['promises'] ?? array( __( 'Pay yearly and get two months free', 'anypress-shop' ), __( '30-day money-back guarantee', 'anypress-shop' ), __( 'Cancel any time from your account', 'anypress-shop' ), __( 'A free anypress.site address, or your own domain', 'anypress-shop' ), __( 'Secure card checkout', 'anypress-shop' ) ) )
			: array( __( 'A one-time payment, not a subscription', 'anypress-shop' ), __( 'Added to your website right after you pay', 'anypress-shop' ), __( 'Pack emails never expire', 'anypress-shop' ), __( 'Secure card checkout', 'anypress-shop' ) );
		$lis   = '';
		foreach ( $items as $item ) {
			$lis .= "<!-- wp:list-item -->\n<li>" . esc_html( $item ) . "</li>\n<!-- /wp:list-item -->\n";
		}
		return do_blocks( "<!-- wp:list {\"className\":\"is-style-ticks\"} -->\n<ul class=\"wp-block-list is-style-ticks\">$lis</ul>\n<!-- /wp:list -->" );
	}
);

/**
 * The Shortcode block wraps its output in a paragraph, which breaks the switcher's list. These render bare.
 */
add_filter(
	'render_block_core/shortcode',
	static function ( $html, $block ) {
		$code = trim( $block['innerHTML'] ?? '' );
		return in_array( $code, array( '[anypress_sizes]', '[anypress_crumbs]', '[anypress_promises]' ), true ) ? do_shortcode( $code ) : $html;
	},
	10,
	2
);

/**
 * Whether the shopper's cart holds a plan that starts with free days. An empty cart counts as yes: the line then
 * describes the plans in general.
 */
function anypress_shop_cart_has_trial() {
	if ( ! class_exists( '\FluentCart\App\Helpers\CartHelper' ) ) {
		return true;
	}
	$cart  = \FluentCart\App\Helpers\CartHelper::getCart();
	$items = $cart ? (array) $cart->cart_data : array();
	if ( ! $items ) {
		return true;
	}
	foreach ( $items as $item ) {
		$info = (array) ( $item['other_info'] ?? array() );
		if ( 'subscription' === ( $info['payment_type'] ?? '' ) && (int) ( $info['trial_days'] ?? 0 ) > 0 ) {
			return true;
		}
	}
	return false;
}

/**
 * The cart and checkout pages end with the shop's promises, and "7 days free to start" (marked anypress-trial-note)
 * is only true for a plan with free days. It is left out when nothing in the cart has them: Care, services, packs, or a
 * plan whose trial was taken out for a returning customer.
 */
add_filter(
	'render_block_core/list-item',
	static function ( $html ) {
		if ( false === strpos( $html, 'anypress-trial-note' ) || ! class_exists( '\FluentCart\Api\StoreSettings' ) ) {
			return $html;
		}
		$settings = new \FluentCart\Api\StoreSettings();
		$pages    = array( (int) $settings->get( 'cart_page_id' ), (int) $settings->get( 'checkout_page_id' ) );
		if ( ! in_array( (int) get_queried_object_id(), $pages, true ) ) {
			return $html;
		}
		return anypress_shop_cart_has_trial() ? $html : '';
	}
);

/**
 * The account page for someone signed out: a sign-in form right there, instead of FluentCart's "Login" button that
 * leads to a second page.
 */
function anypress_shop_sign_in() {
	$account = get_permalink();
	$plans   = (int) get_option( 'anypress_shop_plans_page' );
	$form    = wp_login_form(
		array(
			'echo'           => false,
			'redirect'       => $account,
			'label_username' => __( 'Email address', 'anypress-shop' ),
			'label_log_in'   => __( 'Sign in', 'anypress-shop' ),
			'remember'       => true,
		)
	);
	return '<div class="anypress-sign-in"><div class="anypress-sign-in__form"><h2>' . esc_html__( 'Sign in', 'anypress-shop' ) . '</h2><p>' . esc_html__( 'Use the email address you bought your plan with.', 'anypress-shop' ) . '</p>' . $form
		. '<p class="anypress-sign-in__lost"><a href="' . esc_url( wp_lostpassword_url( $account ) ) . '">' . esc_html__( 'Forgot your password? We’ll email you a link.', 'anypress-shop' ) . '</a></p></div>'
		. '<div class="anypress-sign-in__new"><h3>' . esc_html( ( (array) get_option( 'anypress_shop_brand', array() ) )['signInNew'] ?? __( 'New to AnyPress?', 'anypress-shop' ) ) . '</h3><p>' . esc_html__( 'Your account is made when you buy your first plan. Pick one and you can sign in here a minute later.', 'anypress-shop' ) . '</p>'
		. '<p><a class="wp-element-button" href="' . esc_url( $plans ? get_permalink( $plans ) : home_url( '/' ) ) . '">' . esc_html__( 'See the plans', 'anypress-shop' ) . '</a></p></div></div>';
}
add_filter(
	'render_block_fluent-cart/customer-profile',
	static fn( $html ) => is_user_logged_in() ? $html : anypress_shop_sign_in()
);
add_filter(
	'pre_do_shortcode_tag',
	static fn( $out, $tag ) => ( 'fluent_cart_customer_profile' === $tag && ! is_user_logged_in() ) ? anypress_shop_sign_in() : $out,
	10,
	2
);

/**
 * FluentAuth's Google and GitHub buttons move themselves into WordPress's #loginform, which FluentAffiliate's portal
 * sign-in doesn't have: the move throws and the buttons stay hidden on /affiliates. Give them a place in that form first
 * (this listener runs before FluentAuth's, which is printed later in the page).
 */
add_action(
	'wp_head',
	static function () {
		$content = (string) get_post_field( 'post_content', get_queried_object_id() );
		if ( ! is_singular() || ( ! has_shortcode( $content, 'fluent_affiliate_portal' ) && ! has_block( 'fluent-affiliate/portal', $content ) ) ) {
			return;
		}
		wp_print_inline_script_tag(
			'document.addEventListener("DOMContentLoaded",function(){var f=document.getElementById("fluent_aff_user_login_form");if(f&&!document.getElementById("loginform")){var d=document.createElement("div");d.id="loginform";f.appendChild(d);}});'
		);
	}
);

/**
 * The empty cart says where to go next, and the buttons read like the rest of the shop.
 */
add_filter(
	'gettext_fluent-cart',
	static function ( $text, $original ) {
		if ( 'Your cart is empty.' === $original ) {
			return __( 'Your cart is empty. Pick a plan and it will show up here.', 'anypress-shop' );
		}
		$words = array(
			'Continue Shopping' => __( 'See the plans', 'anypress-shop' ),
			'Add To Cart'       => __( 'Add to cart', 'anypress-shop' ),
			'Buy Now'           => __( 'Buy now', 'anypress-shop' ),
		);
		return $words[ $original ] ?? $text;
	},
	10,
	2
);

/**
 * AnyPress Host's website emails: the AnyPress mark next to the name, the AnyPress colour strip, and support@anypress.io in
 * the footer and Reply-To, as in the AnyPress API's account emails.
 */
if ( empty( ( (array) get_option( 'anypress_shop_brand', array() ) )['whiteLabel'] ) ) {
	add_filter( 'anypress_email_logo_url', static fn () => 'https://anypress.io/logo-512.png' );
	add_filter( 'anypress_email_support_address', static fn () => 'support@anypress.io' );
	add_filter( 'anypress_email_accent', static fn () => 'linear-gradient(90deg,#ffc75a,#ff7a2a,#ee2f5e,#d21fa4)' );
}

/**
 * AnyPress's own shop keeps one copy of each page: the legal pages live on anypress.io, and help pages that were folded
 * into another one send people, and search engines, to the section that has them now. Seller storefronts built from
 * this design keep their own legal pages, so this only runs on shop.anypress.io.
 */
add_action(
	'template_redirect',
	static function () {
		if ( 'shop.anypress.io' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return;
		}
		$moved = array(
			'terms'                                        => 'https://anypress.io/terms',
			'privacy'                                      => 'https://anypress.io/privacy',
			'refund-policy'                                => 'https://anypress.io/refund-policy',
			'docs/refunds'                                 => 'https://anypress.io/refund-policy',
			'docs/create-a-site-from-a-form-with-n8n'      => '/docs/use-anypress-in-n8n/#create-a-site-from-a-form',
			'docs/create-a-site-from-a-payment-with-zapier' => '/docs/use-anypress-in-zapier/#create-a-site-when-a-client-pays',
			'docs/create-a-site-from-a-crm-step-with-make' => '/docs/use-anypress-in-make/#create-a-site-when-a-deal-is-won',
		);
		$path  = trim( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH ), '/' );
		if ( isset( $moved[ $path ] ) ) {
			$to = $moved[ $path ];
			wp_redirect( str_starts_with( $to, '/' ) ? home_url( $to ) : $to, 301, 'AnyPress shop' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed addresses, anypress.io among them.
			exit;
		}
	},
	0
);
add_filter(
	'privacy_policy_url',
	static fn ( $url ) => 'shop.anypress.io' === wp_parse_url( home_url(), PHP_URL_HOST ) ? 'https://anypress.io/privacy' : $url
);
