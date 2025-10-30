<?php
/**
 * Plugin Name: YITH Bundle Auto Price
 * Description: Automatically calculates the sum of bundled product prices for YITH WooCommerce Product Bundles and uses it as the bundle price.
 * Version: 2.0
 * Author: Alberth Albuquerque
 * Text Domain: yith-bundle-auto-price
 * Requires Plugins: woocommerce, yith-woocommerce-product-bundles
 */

defined( 'ABSPATH' ) || exit;

add_action( 'plugins_loaded', 'yith_bundle_auto_price_bootstrap' );

/**
 * Registers hooks once WooCommerce is available.
 */
function yith_bundle_auto_price_bootstrap() {
	if ( ! function_exists( 'wc_price' ) ) {
		return;
	}

	add_filter( 'woocommerce_get_price_html', 'yith_bundle_auto_price_display', 10, 2 );
	add_filter( 'woocommerce_product_get_price', 'yith_bundle_auto_price', 10, 2 );
	add_filter( 'woocommerce_product_get_regular_price', 'yith_bundle_auto_price', 10, 2 );
	add_filter( 'woocommerce_product_get_sale_price', 'yith_bundle_auto_price', 10, 2 );

	add_action( 'admin_enqueue_scripts', 'yith_bundle_auto_price_admin_enqueue_assets' );
	add_action( 'wp_ajax_yith_bundle_auto_price_refresh', 'yith_bundle_auto_price_refresh_ajax' );

    // Try to enable variable products inside YITH bundles when possible.
    // These filters are safe no-ops if the YITH plugin doesn't define them.
    add_filter( 'yith_wcpb_allowed_product_types', 'yith_bundle_auto_price_allow_variable_items' );
    add_filter( 'yith_wcpb_bundled_product_types', 'yith_bundle_auto_price_allow_variable_items' );
    add_filter( 'yith_wcpb_valid_product_types_in_bundle', 'yith_bundle_auto_price_allow_variable_items' );

    // Patch YITH admin handlers after it initializes.
    add_action( 'yith_wcpb_init', 'yith_bundle_auto_price_patch_yith_admin', 99 );
    add_filter( 'yith_wcpb_select_product_box_args', 'yith_bundle_auto_price_force_variable_in_search' );

	// Frontend + cart integration.
	add_action( 'wp_enqueue_scripts', 'yith_bundle_auto_price_frontend_assets' );
	add_action( 'woocommerce_after_cart_item_name', 'yith_bundle_auto_price_cart_editor', 20, 2 );
	add_action( 'woocommerce_before_calculate_totals', 'yith_bundle_auto_price_adjust_cart_bundle_prices', 20 );

	add_action( 'wp_ajax_ybap_update_child_variation', 'yith_bundle_auto_price_update_child_variation_ajax' );
	add_action( 'wp_ajax_nopriv_ybap_update_child_variation', 'yith_bundle_auto_price_update_child_variation_ajax' );
}

/**
 * Filters the price HTML so bundle totals are displayed on the storefront.
 *
 * @param string     $price_html Original price HTML.
 * @param WC_Product $product    Current product.
 *
 * @return string
 */
function yith_bundle_auto_price_display( $price_html, $product ) {
	if ( ! yith_bundle_auto_price_is_bundle( $product ) ) {
		return $price_html;
	}

	$total = yith_calculate_bundle_total( $product );

	if ( $total > 0 ) {
		$price_html = wc_price( $total );
	}

	return $price_html;
}

/**
 * Filters raw prices so WooCommerce uses the bundle total in carts and orders.
 *
 * @param float|int|string $price   Original price value.
 * @param WC_Product       $product Current product.
 *
 * @return float|string
 */
function yith_bundle_auto_price( $price, $product ) {
	// Avoid overriding prices during cart totals adjustment; we set prices there.
	if ( ! empty( $GLOBALS['ybap_cart_pricing'] ) ) {
		return $price;
	}
	if ( ! yith_bundle_auto_price_is_bundle( $product ) ) {
		return $price;
	}

	$total = yith_calculate_bundle_total( $product );

	if ( $total > 0 ) {
		return $total;
	}

	return $price;
}

/**
 * Loads admin JavaScript to allow manual refresh on product edit screens.
 *
 * @param string $hook Current admin screen hook.
 */
function yith_bundle_auto_price_admin_enqueue_assets( $hook ) {
	if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
		return;
	}

	if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'get_current_screen' ) ) {
		return;
	}

	$screen = get_current_screen();

	if ( empty( $screen ) || 'product' !== $screen->post_type ) {
		return;
	}

	$product_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	if ( ! $product_id ) {
		return;
	}

	$product = wc_get_product( $product_id );

	if ( ! $product || ! yith_bundle_auto_price_is_bundle( $product ) ) {
		return;
	}

	$handle = 'yith-bundle-auto-price-admin-refresh';

	wp_register_script(
		$handle,
		plugin_dir_url( __FILE__ ) . 'assets/js/admin-refresh.js',
		array( 'jquery' ),
		'1.0.0',
		true
	);

	wp_localize_script(
		$handle,
		'YithBundleAutoPrice',
		array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'yith_bundle_auto_price_refresh' ),
			'productId' => $product_id,
            'labels'    => array(
                'button'   => esc_html__( 'Update price', 'yith-bundle-auto-price' ),
                'updating' => esc_html__( 'Updating...', 'yith-bundle-auto-price' ),
                'success'  => esc_html__( 'Price updated successfully.', 'yith-bundle-auto-price' ),
                'failed'   => esc_html__( 'Failed to update.', 'yith-bundle-auto-price' ),
            ),
        )
    );

	wp_enqueue_script( $handle );
}

/**
 * Handles AJAX refresh requests, recalculating the bundle total.
 */
function yith_bundle_auto_price_refresh_ajax() {
	if ( ! function_exists( 'wc_get_product' ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'WooCommerce is not available.', 'yith-bundle-auto-price' ),
			),
			400
		);
	}

	check_ajax_referer( 'yith_bundle_auto_price_refresh', 'nonce' );

	$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;

	if ( ! $product_id ) {
		wp_send_json_error(
            array(
                'message' => __( 'Invalid product.', 'yith-bundle-auto-price' ),
            ),
            400
        );
	}

	$product = wc_get_product( $product_id );

	if ( ! $product || ! yith_bundle_auto_price_is_bundle( $product ) ) {
		wp_send_json_error(
            array(
                'message' => __( 'Product not found or not a bundle.', 'yith-bundle-auto-price' ),
            ),
            404
        );
	}

	$total = yith_calculate_bundle_total( $product );

	wp_send_json_success(
		array(
			'price_html' => wc_price( $total ),
			'price'      => (float) $total,
		)
	);
}

/**
 * Checks whether the provided product is a YITH bundle.
 *
 * @param mixed $product Product instance.
 *
 * @return bool
 */
function yith_bundle_auto_price_is_bundle( $product ) {
	return is_object( $product )
		&& method_exists( $product, 'get_type' )
		&& 'yith_bundle' === $product->get_type();
}

/**
 * After YITH initializes, replace the admin AJAX that blocks variable products in the free version,
 * and make sure the product search includes variables.
 */
function yith_bundle_auto_price_patch_yith_admin() {
    if ( ! function_exists( 'yith_wcpb_admin' ) ) {
        return;
    }

    $admin = yith_wcpb_admin();
    if ( $admin ) {
        remove_action( 'wp_ajax_yith_wcpb_add_product_in_bundle', array( $admin, 'add_product_in_bundle' ) );
    }

    add_action( 'wp_ajax_yith_wcpb_add_product_in_bundle', 'yith_bundle_auto_price_add_product_in_bundle_allow_variable' );
}

/**
 * Clone of YITH free handler without the "simple only" limitation.
 *
 * Expected POST: id, bundle_id, product_id
 */
function yith_bundle_auto_price_add_product_in_bundle_allow_variable() {
    $response = array();

    if ( function_exists( 'check_ajax_referer' ) && check_ajax_referer( 'yith-wcpb-add-product-to-bundle', 'security', false ) && isset( $_POST['id'], $_POST['bundle_id'], $_POST['product_id'] ) ) {
        $metabox_id = intval( $_POST['id'] );
        $bundle_id  = absint( $_POST['bundle_id'] );
        $product_id = absint( $_POST['product_id'] );

        $product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
        if ( ! $product ) {
        $response['error'] = esc_html__( 'Invalid product.', 'yith-bundle-auto-price' );
        } else {
            $bundle_product = function_exists( 'wc_get_product' ) ? wc_get_product( $bundle_id ) : false;
            if ( ! $bundle_product ) {
                $response['error'] = esc_html__( 'Invalid bundle.', 'yith-bundle-auto-price' );
            } else {
                if ( class_exists( 'YITH_WC_Bundled_Item' ) ) {
                    $bundled_item = new YITH_WC_Bundled_Item( $bundle_product, $metabox_id, compact( 'product_id' ) );
                } else {
                    $bundled_item = false;
                }

                ob_start();
                if ( function_exists( 'yith_wcpb_get_view' ) ) {
                    yith_wcpb_get_view( '/admin/bundled-item.php', compact( 'metabox_id', 'bundled_item' ) );
                }
                $response['html'] = ob_get_clean();
            }
        }
    } else {
        $response['error'] = esc_html__( 'Something went wrong. Try again!', 'yith-bundle-auto-price' );
    }

    wp_send_json( $response );
}

/**
 * Enqueue frontend assets. Hides variation selectors on product page and loads cart editor JS on cart.
 */
function yith_bundle_auto_price_frontend_assets() {
	if ( function_exists( 'is_product' ) && is_product() && ! is_cart() ) {
		$css = '.single-product .yith-wcpb-bundled-item .variations_form, .single-product .yith-wcpb-bundled-item .variations { display: none !important; }';
		wp_register_style( 'yith-bundle-auto-price-frontend', false );
		wp_enqueue_style( 'yith-bundle-auto-price-frontend' );
		wp_add_inline_style( 'yith-bundle-auto-price-frontend', $css );
	}

    if ( function_exists( 'is_cart' ) && is_cart() ) {
        $handle = 'yith-bundle-auto-price-cart-editor';
        wp_register_script(
            $handle,
            plugin_dir_url( __FILE__ ) . 'assets/js/cart-variation-editor.js',
            array( 'jquery' ),
            '1.0.0',
            true
        );
        wp_enqueue_style(
            'yith-bundle-auto-price-cart',
            plugin_dir_url( __FILE__ ) . 'assets/css/cart.css',
            array(),
            '1.0.0'
        );

        wp_localize_script(
            $handle,
            'YithBundleAutoPriceCart',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'ybap_update_child_variation' ),
            'labels'  => array(
                'updating' => esc_html__( 'Updating variation...', 'yith-bundle-auto-price' ),
                'failed'   => esc_html__( 'Failed to update.', 'yith-bundle-auto-price' ),
            ),
        )
    );

		wp_enqueue_script( $handle );
	}
}

/**
 * Renders variation selectors for variable children inside bundle parent on the cart page only.
 *
 * @param string $cart_item_name
 * @param array  $cart_item
 */
function yith_bundle_auto_price_cart_editor( $cart_item, $cart_item_key ) {
    if ( ! isset( $cart_item['data'] ) || ! is_object( $cart_item['data'] ) ) {
        return;
    }

    $product = $cart_item['data'];

	if ( ! yith_bundle_auto_price_is_bundle( $product ) ) {
		return;
	}

	if ( ! method_exists( $product, 'get_bundled_items' ) ) {
		return;
	}

	$items = (array) $product->get_bundled_items();
	if ( empty( $items ) ) {
		return;
	}

    $cart_key = isset( $cart_item['key'] ) ? $cart_item['key'] : ( isset( $cart_item['cart_item_key'] ) ? $cart_item['cart_item_key'] : (string) $cart_item_key );
	$map      = yith_bundle_auto_price_get_session_map();
	$forced   = isset( $map[ $cart_key ] ) ? (array) $map[ $cart_key ] : array();

    echo '<fieldset class="yith-bundle-auto-price-cart-editor" data-parent-key="' . esc_attr( $cart_key ) . '">';
    echo '<legend class="ybap-title">' . esc_html__( 'Choose variations for the bundle items', 'yith-bundle-auto-price' ) . '</legend>';
    echo '<ul class="ybap-items">';

	foreach ( $items as $item ) {
		$child_product = yith_bundle_auto_price_get_child_from_item( $item );
        if ( ! $child_product ) {
            continue;
        }

		// Get a stable base id for mapping (variable id for variable/variation).
		$base_id = yith_bundle_auto_price_get_variable_base_id( $child_product );

		// Only show selector for variable/variation products.
		if ( ! $child_product->is_type( 'variable' ) && ! $child_product->is_type( 'variation' ) ) {
			continue;
		}

		// For variations, get parent variable for listing options.
		$variable = $child_product->is_type( 'variation' ) ? wc_get_product( $child_product->get_parent_id() ) : $child_product;
		if ( ! $variable || ! method_exists( $variable, 'get_children' ) ) {
			continue;
		}

		$current_var_id = 0;
		if ( isset( $forced[ $base_id ] ) ) {
			$current_var_id = (int) $forced[ $base_id ];
		} elseif ( $child_product->is_type( 'variation' ) ) {
			$current_var_id = $child_product->get_id();
		}

		$children = (array) $variable->get_children();
		if ( empty( $children ) ) {
			continue;
		}

        echo '<li class="ybap-item">';
        echo '<div class="ybap-item-name">' . esc_html( $variable->get_name() ) . '</div>';
        echo '<div class="ybap-item-control">';
        echo '<select class="ybap-variation-select" aria-label="' . esc_attr__( 'Select variation', 'yith-bundle-auto-price' ) . ' - ' . esc_attr( $variable->get_name() ) . '" data-child-base-id="' . esc_attr( $base_id ) . '">';
        echo '<option value="">' . esc_html__( 'Select a variation', 'yith-bundle-auto-price' ) . '</option>';

		foreach ( $children as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
				continue;
			}
			$label = $variation->get_attribute_summary();
			if ( ! $label ) {
				$label = '#' . $variation_id;
			}
			$price_text = '';
			if ( method_exists( $variation, 'get_price' ) ) {
				$price_text = wp_strip_all_tags( wc_price( (float) $variation->get_price() ) );
			}
			echo '<option value="' . esc_attr( $variation_id ) . '"' . selected( $current_var_id, $variation_id, false ) . '>' . esc_html( $label ) . ( $price_text ? ' - ' . esc_html( $price_text ) : '' ) . '</option>';
		}

        echo '</select>';
        echo '</div>';
        echo '</li>';
	}

    echo '</ul>';
    echo '</fieldset>';
}

/**
 * Returns Woo session variation map per cart item key.
 *
 * @return array
 */
function yith_bundle_auto_price_get_session_map() {
	$map = array();
	if ( function_exists( 'WC' ) && WC()->session ) {
		$stored = WC()->session->get( 'ybap_cart_variations' );
		if ( is_array( $stored ) ) {
			$map = $stored;
		}
	}
	return $map;
}

/**
 * Stores Woo session variation map per cart item key.
 *
 * @param array $map
 */
function yith_bundle_auto_price_set_session_map( $map ) {
	if ( function_exists( 'WC' ) && WC()->session ) {
		WC()->session->set( 'ybap_cart_variations', (array) $map );
	}
}

/**
 * AJAX: saves selected variation for a variable child inside a bundle cart item.
 */
function yith_bundle_auto_price_update_child_variation_ajax() {
	check_ajax_referer( 'ybap_update_child_variation', 'nonce' );

	$cart_key   = isset( $_POST['cart_key'] ) ? wc_clean( wp_unslash( $_POST['cart_key'] ) ) : '';
	$child_base = isset( $_POST['child_base_id'] ) ? absint( $_POST['child_base_id'] ) : 0;
	$variation  = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;

	if ( ! $cart_key || ! $child_base || ! $variation ) {
		wp_send_json_error( array( 'message' => __( 'Dados inválidos.', 'yith-bundle-auto-price' ) ), 400 );
	}

	$map = yith_bundle_auto_price_get_session_map();

	if ( ! isset( $map[ $cart_key ] ) ) {
		$map[ $cart_key ] = array();
	}

	$map[ $cart_key ][ $child_base ] = $variation;

	yith_bundle_auto_price_set_session_map( $map );

        wp_send_json_success( array( 'message' => __( 'Variation updated.', 'yith-bundle-auto-price' ) ) );
}

/**
 * For a product that can be variable/variation, returns the variable base product id used for mapping.
 *
 * @param WC_Product $product
 * @return int
 */
function yith_bundle_auto_price_get_variable_base_id( $product ) {
	if ( ! is_object( $product ) || ! method_exists( $product, 'get_type' ) ) {
		return 0;
	}
	if ( $product->is_type( 'variation' ) ) {
		return (int) $product->get_parent_id();
	}
	return (int) $product->get_id();
}

/**
 * Adjusts the price of bundle parent items in cart based on chosen variations stored in session.
 *
 * @param WC_Cart $cart
 */
function yith_bundle_auto_price_adjust_cart_bundle_prices( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}

	if ( empty( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
		return;
	}

	$map = yith_bundle_auto_price_get_session_map();

	// Prevent our global price filters from interfering while we set prices directly.
	$GLOBALS['ybap_cart_pricing'] = 1;

	foreach ( $cart->get_cart() as $key => $line ) {
		if ( empty( $line['data'] ) || ! is_object( $line['data'] ) ) {
			continue;
		}
		$product = $line['data'];
		if ( ! yith_bundle_auto_price_is_bundle( $product ) ) {
			continue;
		}

		$total = 0.0;
		if ( method_exists( $product, 'get_bundled_items' ) ) {
			$items   = (array) $product->get_bundled_items();
			$forceds = isset( $map[ $key ] ) ? (array) $map[ $key ] : array();

			foreach ( $items as $bundled ) {
				$child  = yith_bundle_auto_price_get_child_from_item( $bundled );
				$qty    = yith_bundle_auto_price_get_child_quantity( $bundled );
				if ( ! $child ) {
					continue;
				}

				$base_id = yith_bundle_auto_price_get_variable_base_id( $child );
				$price   = 0.0;

				// If a forced variation is present for this child, use it.
				if ( $base_id && isset( $forceds[ $base_id ] ) && $forceds[ $base_id ] ) {
					$var_id   = (int) $forceds[ $base_id ];
					$variation = wc_get_product( $var_id );
					if ( $variation && is_object( $variation ) && $variation->is_type( 'variation' ) ) {
						$price = (float) $variation->get_price();
					}
				}

				if ( $price <= 0 ) {
					$price = yith_bundle_auto_price_get_child_price( $child, $product, $bundled );
				}

				if ( $price > 0 ) {
					$total += (float) $price * max( 0, (float) $qty );
				}
			}
		}

        if ( $total > 0 ) {
            if ( method_exists( $line['data'], 'set_price' ) ) {
                $line['data']->set_price( (float) $total );
            }
            if ( method_exists( $line['data'], 'set_regular_price' ) ) {
                $line['data']->set_regular_price( (float) $total );
            }
            if ( method_exists( $line['data'], 'set_sale_price' ) ) {
                $line['data']->set_sale_price( (float) $total );
            }
        }
	}

	unset( $GLOBALS['ybap_cart_pricing'] );
}

/**
 * Calculates the aggregated price of all bundled products.
 *
 * @param WC_Product $bundle_product Bundle product instance.
 *
 * @return float
 */
function yith_calculate_bundle_total( $bundle_product ) {
	$total = 0.0;

	if ( ! is_object( $bundle_product ) || ! method_exists( $bundle_product, 'get_bundled_items' ) ) {
		return $total;
	}

	$items = $bundle_product->get_bundled_items();

	if ( empty( $items ) || ! is_array( $items ) ) {
		return $total;
	}

	foreach ( $items as $item ) {
		$child_product = yith_bundle_auto_price_get_child_from_item( $item );
		$quantity      = yith_bundle_auto_price_get_child_quantity( $item );

		if ( ! $child_product ) {
			continue;
		}

		$child_price = yith_bundle_auto_price_get_child_price( $child_product, $bundle_product, $item );

        if ( $child_price < 0 ) {
            continue;
        }

		$total += (float) $child_price * $quantity;
	}

	/**
	 * Allows customization of the final bundle total.
	 *
	 * Example: return $total * 0.9; // apply a 10% discount.
	 *
	 * @param float      $total          Calculated total.
	 * @param WC_Product $bundle_product Bundle product instance.
	 * @param array      $items          Raw bundled items.
	 */
	return (float) apply_filters( 'yith_bundle_auto_price_total', $total, $bundle_product, $items );
}

/**
 * Allow variable products inside YITH bundle items.
 *
 * @param array $types Allowed types.
 * @return array
 */
function yith_bundle_auto_price_allow_variable_items( $types ) {
    // $types can be an associative map: [ slug => label ].
    if ( ! is_array( $types ) ) {
        $types = array();
    }

    $is_assoc = count( array_filter( array_keys( $types ), 'is_string' ) ) > 0;

    if ( $is_assoc ) {
        if ( ! isset( $types['simple'] ) ) {
            $types['simple'] = 'Simple';
        }
        if ( ! isset( $types['variable'] ) ) {
            $types['variable'] = 'Variable';
        }
    } else {
        if ( ! in_array( 'simple', $types, true ) ) {
            $types[] = 'simple';
        }
        if ( ! in_array( 'variable', $types, true ) ) {
            $types[] = 'variable';
        }
    }

    return $types;
}

/**
 * Force variable products to be included in the admin search box.
 *
 * @param array $args WC_Product_Query args.
 * @return array
 */
function yith_bundle_auto_price_force_variable_in_search( $args ) {
    if ( empty( $args['type'] ) ) {
        $args['type'] = array( 'simple', 'variable' );
    } else {
        $types = (array) $args['type'];
        if ( ! in_array( 'variable', $types, true ) ) {
            $types[] = 'variable';
        }
        if ( ! in_array( 'simple', $types, true ) ) {
            $types[] = 'simple';
        }
        $args['type'] = $types;
    }
    return $args;
}

/**
 * Extracts the bundled child product object from different YITH item shapes.
 *
 * @param mixed $item Bundled item (array|object).
 * @return WC_Product|false
 */
function yith_bundle_auto_price_get_child_from_item( $item ) {
	$child_product = false;

	if ( is_array( $item ) ) {
		// Prefer explicitly selected variation if present.
		if ( isset( $item['variation_id'] ) && (int) $item['variation_id'] > 0 ) {
			$maybe = wc_get_product( (int) $item['variation_id'] );
			if ( $maybe && is_object( $maybe ) ) {
				$child_product = $maybe;
			}
		}

		if ( ! $child_product ) {
			if ( isset( $item['product_obj'] ) && is_object( $item['product_obj'] ) ) {
				$child_product = $item['product_obj'];
			} elseif ( isset( $item['product'] ) && is_object( $item['product'] ) ) {
				$child_product = $item['product'];
			}
		}
	} elseif ( is_object( $item ) ) {
		// Many bundle item classes expose a variation id.
		if ( method_exists( $item, 'get_variation_id' ) ) {
			$vid = (int) $item->get_variation_id();
			if ( $vid > 0 ) {
				$maybe = wc_get_product( $vid );
				if ( $maybe && is_object( $maybe ) ) {
					$child_product = $maybe;
				}
			}
		} elseif ( property_exists( $item, 'variation_id' ) && (int) $item->variation_id > 0 ) {
			$maybe = wc_get_product( (int) $item->variation_id );
			if ( $maybe && is_object( $maybe ) ) {
				$child_product = $maybe;
			}
		}

		if ( ! $child_product ) {
			if ( method_exists( $item, 'get_product' ) ) {
				$child_product = $item->get_product();
			} elseif ( property_exists( $item, 'product_obj' ) && is_object( $item->product_obj ) ) {
				$child_product = $item->product_obj;
			}
		}
	}

	return ( is_object( $child_product ) && method_exists( $child_product, 'get_type' ) ) ? $child_product : false;
}

/**
 * Extracts quantity from a bundled item, defaulting to 1.
 *
 * @param mixed $item Bundled item (array|object).
 * @return float
 */
function yith_bundle_auto_price_get_child_quantity( $item ) {
	$quantity = 1.0;

	if ( is_array( $item ) ) {
		if ( isset( $item['quantity'] ) ) {
			$quantity = (float) $item['quantity'];
		}
	} elseif ( is_object( $item ) ) {
		if ( method_exists( $item, 'get_quantity' ) ) {
			$quantity = (float) $item->get_quantity();
		} elseif ( isset( $item->quantity ) ) {
			$quantity = (float) $item->quantity;
		}
	}

	return max( 0, $quantity );
}

/**
 * Resolves the effective price for a bundled child product, including variable products.
 *
 * Strategy for variable products:
 * - If a default variation is set and exists, use its price.
 * - Otherwise, use min or max variation price according to filter
 *   'yith_bundle_auto_price_variable_strategy' (min by default).
 *
 * @param WC_Product $product        Child product (simple|variation|variable).
 * @param WC_Product $bundle_product Parent bundle product.
 * @param mixed      $item           Raw bundled item data.
 *
 * @return float
 */
function yith_bundle_auto_price_get_child_price( $product, $bundle_product, $item ) {
	$price = 0.0;

	if ( ! is_object( $product ) || ! method_exists( $product, 'get_type' ) ) {
		return $price;
	}

	// Variations: use their direct price.
	if ( $product->is_type( 'variation' ) ) {
		$price = (float) $product->get_price();

		return (float) apply_filters( 'yith_bundle_auto_price_child_price', $price, $product, $bundle_product, $item );
	}

    // Variable products: try forced/default variation, else min/max variation price.
    if ( $product->is_type( 'variable' ) ) {
        $strategy = apply_filters( 'yith_bundle_auto_price_variable_strategy', 'min', $product, $bundle_product, $item ); // 'min' | 'max' | 'default' | 'min_or_default' | 'max_or_default'.

        // Allow integrators (e.g., Printful flows) to force a specific variation ID/attributes.
        $forced_variation_id  = (int) apply_filters( 'yith_bundle_auto_price_forced_variation_id', 0, $product, $bundle_product, $item );
        $forced_variation_att = (array) apply_filters( 'yith_bundle_auto_price_forced_variation_attributes', array(), $product, $bundle_product, $item );

        if ( $forced_variation_id > 0 ) {
            $variation = wc_get_product( $forced_variation_id );
            if ( $variation && is_object( $variation ) && $variation->is_type( 'variation' ) ) {
                $price = (float) $variation->get_price();
                return (float) apply_filters( 'yith_bundle_auto_price_child_price', $price, $variation, $bundle_product, $item );
            }
        } elseif ( ! empty( $forced_variation_att ) ) {
            $var_id = yith_bundle_auto_price_find_matching_variation_id( $product, $forced_variation_att );
            if ( $var_id ) {
                $variation = wc_get_product( $var_id );
                if ( $variation && is_object( $variation ) ) {
                    $price = (float) $variation->get_price();
                    return (float) apply_filters( 'yith_bundle_auto_price_child_price', $price, $variation, $bundle_product, $item );
                }
            }
        }

		// If forced to use the default variation when available.
		$try_default = in_array( $strategy, array( 'default', 'min_or_default', 'max_or_default' ), true )
			? true
			: apply_filters( 'yith_bundle_auto_price_variable_match_default', true, $product, $bundle_product, $item );

        if ( $try_default ) {
            $default_attrs = method_exists( $product, 'get_default_attributes' ) ? (array) $product->get_default_attributes() : array();
            $variation_id = yith_bundle_auto_price_find_matching_variation_id( $product, $default_attrs );

            if ( $variation_id ) {
                $variation = wc_get_product( $variation_id );

                if ( $variation && is_object( $variation ) ) {
                    $price = (float) $variation->get_price();
                }
            }
        }

        if ( $price <= 0 ) {
            $mode  = 'min';
            $valid = array( 'min', 'max' );
            if ( in_array( $strategy, $valid, true ) ) {
                $mode = $strategy;
            } elseif ( 'max_or_default' === $strategy ) {
                $mode = 'max';
            }

            if ( method_exists( $product, 'get_variation_price' ) ) {
                // Use display-aware variation price to respect WooCommerce tax/visibility settings
                // and avoid choosing invisible/out-of-stock variants when possible.
                $price = (float) $product->get_variation_price( $mode, true );
            } else {
                $price = (float) $product->get_price();
            }
        }

		return (float) apply_filters( 'yith_bundle_auto_price_child_price', $price, $product, $bundle_product, $item );
	}

	// Fallback: simple and other product types.
	$price = (float) $product->get_price();

	return (float) apply_filters( 'yith_bundle_auto_price_child_price', $price, $product, $bundle_product, $item );
}

/**
 * Finds a variation ID that matches a set of attributes for a variable product.
 *
 * @param WC_Product_Variable $variable      Variable product.
 * @param array               $attributes    Attribute map (e.g. [ 'pa_size' => 'm' ]).
 * @return int Variation ID or 0 if none.
 */
function yith_bundle_auto_price_find_matching_variation_id( $variable, $attributes ) {
	if ( ! is_object( $variable ) || ! method_exists( $variable, 'get_children' ) ) {
		return 0;
	}

	$attributes = array_filter( (array) $attributes );

	if ( empty( $attributes ) ) {
		return 0;
	}

	$children = (array) $variable->get_children();

    foreach ( $children as $variation_id ) {
        $var = wc_get_product( $variation_id );

		if ( ! $var || ! is_object( $var ) ) {
			continue;
		}

        $var_attrs = function_exists( 'wc_get_product_variation_attributes' ) ? wc_get_product_variation_attributes( $variation_id ) : array();

		// Normalize keys coming as 'attribute_pa_x' => 'value'.
		$normalized = array();
		foreach ( (array) $var_attrs as $k => $v ) {
			$k                = 0 === strpos( $k, 'attribute_' ) ? substr( $k, 10 ) : $k;
			$normalized[ $k ] = $v;
		}

        $match = true;
        foreach ( $attributes as $k => $v ) {
            $k      = 0 === strpos( $k, 'attribute_' ) ? substr( $k, 10 ) : $k;
            $lhs    = isset( $normalized[ $k ] ) ? (string) $normalized[ $k ] : '';
            $rhs    = (string) $v;
            $lhs_lc = function_exists( 'wc_strtolower' ) ? wc_strtolower( $lhs ) : strtolower( $lhs );
            $rhs_lc = function_exists( 'wc_strtolower' ) ? wc_strtolower( $rhs ) : strtolower( $rhs );
            if ( $lhs_lc !== $rhs_lc ) {
                $match = false;
                break;
            }
        }

		if ( $match ) {
			return (int) $variation_id;
		}
	}

	return 0;
}
