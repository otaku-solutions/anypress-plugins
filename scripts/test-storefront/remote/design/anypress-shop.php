<?php
/**
 * Plugin Name: AnyPress shop
 * Description: The shop's block styles (sketch panels, tick lists, size table) and two small shortcodes for the plan pages (the size switcher and the way back to the plans), and the AnyPress logo and support address in AnyPress Host's emails. Installed by the shop's `design` step.
 * Version: 1.5.0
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

/**
 * Black Friday 2026 on AnyPress's own shop: pay yearly for a website plan between Fri Nov 27 and Mon Nov 30, 11:59 PM
 * PT, and the first month of Care is free. Each such order gets its own one-use code (100% off Care Monthly's first
 * payment only; FluentCart turns it into a one-month trial with the card saved, then Care bills at full price) and an
 * email with a link that opens Care's checkout with the code applied and the new website chosen.
 *
 * The deal: start and end (when the order was placed) and the moment the code stops working, all UTC. Only AnyPress's
 * own shop and its staging copy run it; the anypress_shop_care_deal filter turns it on elsewhere (tests) or off (null).
 */
function anypress_shop_care_deal() {
	$host = wp_parse_url( home_url(), PHP_URL_HOST );
	$deal = in_array( $host, array( 'shop.anypress.io', 'shop-staging.anypress.io' ), true )
		? array(
			'start'   => '2026-11-27 08:00:00',
			'end'     => '2026-12-01 07:59:59',
			'expires' => '2027-02-01 07:59:59',
		)
		: null;
	return apply_filters( 'anypress_shop_care_deal', $deal );
}

/** Care Monthly's variation id (the Care product, slug "care"), or 0. */
function anypress_shop_care_monthly() {
	$care = get_page_by_path( 'care', OBJECT, 'fluent-products' );
	if ( ! $care || 'publish' !== $care->post_status ) {
		return 0;
	}
	foreach ( \FluentCart\App\Models\ProductVariation::query()->where( 'post_id', $care->ID )->get() as $variation ) {
		$info = (array) $variation->other_info;
		if ( 'subscription' === $variation->payment_type && 'monthly' === ( $info['repeat_interval'] ?? '' ) ) {
			return (int) $variation->id;
		}
	}
	return 0;
}

/**
 * The website (subscription id) a yearly website plan in the order made: 0 when the order has no such plan, -1 when it
 * has one but its subscription can't be found (the link then lets the buyer pick the website).
 */
function anypress_shop_yearly_plan_website( $order ) {
	foreach ( \FluentCart\App\Models\OrderItem::query()->where( 'order_id', $order->id )->get() as $item ) {
		$variation = \FluentCart\App\Models\ProductVariation::query()->find( (int) $item->object_id );
		$feed      = \FluentCart\App\Models\ProductMeta::query()->where( 'object_id', (int) $item->post_id )->where( 'meta_key', 'anypress_provisioning' )->value( 'meta_value' );
		if ( is_string( $feed ) ) {
			$feed = json_decode( $feed, true );
		}
		if ( ! $variation || 'yearly' !== ( ( (array) $variation->other_info )['repeat_interval'] ?? '' ) || ! is_array( $feed ) ) {
			continue;
		}
		if ( ! \AnyPressHost\Commerce\FluentCart\AnyPressProvisioningIntegration::is_plan( $feed ) ) {
			continue;
		}
		$website = (int) \FluentCart\App\Models\Subscription::query()->where( 'parent_order_id', $order->id )->where( 'variation_id', (int) $variation->id )->value( 'id' );
		return $website ? $website : -1;
	}
	return 0;
}

/**
 * fluent_cart/order_paid_done: the code and the email, once per order.
 *
 * @param array $data FluentCart's order-paid data; 'order' is the Order.
 * @return string The code made, or '' when the order doesn't qualify or already has one.
 */
function anypress_shop_care_deal_order_paid( $data ) {
	$deal  = anypress_shop_care_deal();
	$order = is_array( $data ) ? ( $data['order'] ?? null ) : null;
	if ( ! $deal || ! $order || ! class_exists( '\AnyPressHost\Commerce\FluentCart\AnyPressProvisioningIntegration' ) ) {
		return '';
	}
	// When the order was placed, as stored (UTC), not the model's date object.
	$placed = (string) ( $order->getAttributes()['created_at'] ?? '' );
	if ( $placed < $deal['start'] || $placed > $deal['end'] ) {
		return '';
	}
	if ( \FluentCart\App\Models\OrderMeta::query()->where( 'order_id', $order->id )->where( 'meta_key', '_anypress_bf_care_code' )->exists() ) {
		return '';
	}
	$website = anypress_shop_yearly_plan_website( $order );
	$care    = anypress_shop_care_monthly();
	if ( ! $website || ! $care ) {
		return '';
	}

	$code   = 'BFCARE-' . strtoupper( wp_generate_password( 8, false ) );
	$coupon = \FluentCart\App\Models\Coupon::create(
		array(
			'title'            => 'Black Friday: first month of Care free, order ' . $order->id,
			'code'             => $code,
			'status'           => 'active',
			'type'             => 'percentage',
			'amount'           => 100,
			'stackable'        => 'no',
			'priority'         => 0,
			'use_count'        => 0,
			'show_on_checkout' => 'no',
			'notes'            => 'Made for order ' . $order->id . ' by the AnyPress shop plugin',
			'start_date'       => $deal['start'],
			'end_date'         => $deal['expires'],
			'conditions'       => array(
				'is_recurring'        => 'no',
				'max_uses'            => 1,
				'max_per_customer'    => 0,
				'apply_to_whole_cart' => 'no',
				'apply_to_quantity'   => 'no',
				'included_products'   => array( $care ),
				'excluded_products'   => array(),
				'included_categories' => array(),
				'excluded_categories' => array(),
				'min_purchase_amount' => 0,
				'max_discount_amount' => 0,
				'max_purchase_amount' => 0,
				'min_amount_basis'    => 'subtotal',
			),
		)
	);
	\FluentCart\App\Models\OrderMeta::query()->create(
		array(
			'order_id'   => $order->id,
			'meta_key'   => '_anypress_bf_care_code', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- FluentCart's own order meta table.
			'meta_value' => $code, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);

	$args = array(
		'fluent-cart' => 'instant_checkout',
		'item_id'     => $care,
		'quantity'    => 1,
		'coupons'     => $code,
	);
	if ( $website > 0 ) {
		$args['anypress_website'] = $website;
	}
	$link     = add_query_arg( $args, site_url( '/' ) );
	$last_day = wp_date( 'F j, Y', strtotime( $deal['expires'] . ' UTC' ), new DateTimeZone( 'America/Los_Angeles' ) );
	$customer = $order->customer;
	$name     = $customer ? trim( (string) $customer->first_name ) : '';
	$subject  = 'Your first month of Care is free';
	$body     = '<p>Hi ' . esc_html( $name ? $name : 'there' ) . ',</p>'
		. '<p>Thanks for paying yearly. As promised, your first month of Care is free ($79 value).</p>'
		. '<p>Add Care to your website with this link. The first month is $0, then $79 a month until you cancel:</p>'
		. '<p><a href="' . esc_url( $link ) . '">Add Care for free</a></p>'
		. '<p>Your code is <strong>' . esc_html( $code ) . '</strong>. It works once, until ' . esc_html( $last_day ) . '.</p>';
	$to = $customer ? (string) $customer->email : '';
	if ( $to && class_exists( '\AnyPressHost\Features\Notifications' ) ) {
		wp_mail( $to, $subject, \AnyPressHost\Features\Notifications::wrap_html( $body, $subject ), \AnyPressHost\Features\Notifications::headers() );
	}
	if ( function_exists( 'fluent_cart_add_log' ) ) {
		fluent_cart_add_log(
			'Black Friday Care code',
			'Made ' . $code . ' (coupon ' . $coupon->id . ') and emailed the link to ' . $to . '.',
			'info',
			array(
				'module_name' => 'order',
				'module_id'   => $order->id,
			)
		);
	}
	return $code;
}
add_action( 'fluent_cart/order_paid_done', 'anypress_shop_care_deal_order_paid', 30, 1 );
