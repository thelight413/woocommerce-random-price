<?php
/**
 * Plugin Name: Woocommerce Randomize Price
 * Description: Randomize price at checkout
 * Version: 1.0
 */
defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

include 'ticket-engine.php';
include 'helpers.php';
register_activation_hook( __FILE__, 'tcf_create_tickets_table' );

function tcf_create_tickets_table() {
    global $wpdb;

    $table_name      = $wpdb->prefix . 'tcf_tickets';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "
        CREATE TABLE $table_name (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            product_id BIGINT UNSIGNED NOT NULL,
			variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            ticket_number DECIMAL(10,2) NOT NULL,
			prize VARCHAR(255) NULL,
            status ENUM('available','reserved','sold') NOT NULL DEFAULT 'available',
            order_id BIGINT UNSIGNED NULL,
            user_id BIGINT UNSIGNED NULL,
            reserved_at DATETIME NULL,
            sold_at DATETIME NULL,
            UNIQUE KEY product_variation_ticket_unique (product_id, variation_id, ticket_number),
            KEY product_variation_status_idx (product_id, variation_id, status)
        ) $charset_collate;
    ";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
}
add_action( 'save_post_product', function( $post_id, $post, $update ) {
    if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
        return;
    }

    $product = wc_get_product( $post_id );
    if ( ! $product ) {
        return;
    }

    if ( $product->is_type( 'variable' ) ) {
        foreach ( $product->get_children() as $variation_id ) {
            tcf_generate_tickets_for_single_owner( $post_id, $variation_id );
        }
    } else {
        // simple product: variation_id = 0
        tcf_generate_tickets_for_single_owner( $post_id, 0 );
    }
}, 20, 3 );

function tcf_generate_tickets_for_single_owner( $product_id, $variation_id ) {
    global $wpdb;

    $table    = $wpdb->prefix . 'tcf_tickets';
    $owner_id = $variation_id ?: $product_id; // where meta lives (variation or parent)

    // --- 1) Read config/meta for this owner ---

    $max_value = get_post_meta( $owner_id, 'max_ticket_value', true );
    $increment = get_post_meta( $owner_id, 'increment', true );
    $rounds    = get_post_meta( $owner_id, 'rounds', true );
    $onlyeven  = get_post_meta( $owner_id, 'onlyeven', true ) === 'yes';

    // Fallback: if max_value not set, use price
    if ( $max_value === '' || $max_value === null ) {
        $max_value = get_post_meta( $owner_id, '_price', true );
    }

    $max_value = (float) $max_value;
    $increment = $increment !== '' ? (float) $increment : 1.0;
    $rounds    = $rounds ? (int) $rounds : 1;

    if ( $max_value <= 0 || $increment <= 0 || $rounds <= 0 ) {
        return; // nothing sensible to generate
    }

    // Prize map JSON: {"1":"ticket prize","6":"ticket prize"}
    $prize_json = get_post_meta( $owner_id, 'prize_numbers', true );
    $prize_raw  = json_decode( $prize_json, true );
    if ( ! is_array( $prize_raw ) ) {
        $prize_raw = [];
    }

    // Normalize prize keys (so "1", "1.0", "1.00" all become "1")
    $prize_map = [];
    foreach ( $prize_raw as $k => $v ) {
        $key               = tcf_normalize_ticket_key( $k );
        $prize_map[ $key ] = $v;
    }

    // --- 2) Desired tickets from config ---

    // desired_tickets: key = "1", "2.5", value = ['number' => float, 'prize' => string|null]
    $desired_tickets = [];

    for ( $r = 0; $r < $rounds; $r++ ) {
        for ( $v = 1.0; $v <= $max_value + 0.00001; $v += $increment ) {
            $value = round( $v, 2 );

            if ( $onlyeven && ( (int) $value % 2 !== 0 ) ) {
                continue;
            }

            $key   = tcf_normalize_ticket_key( $value );
            $prize = $prize_map[ $key ] ?? null;

            $desired_tickets[ $key ] = [
                'number' => $value,
                'prize'  => $prize,
            ];
        }
    }

    if ( empty( $desired_tickets ) ) {
        return;
    }

    // --- 3) Existing tickets for this (product_id, variation_id) ---

    $existing_rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT ticket_number, status, prize
             FROM $table
             WHERE product_id = %d
               AND variation_id = %d",
            $product_id,
            $variation_id
        ),
        ARRAY_A
    );

    $existing_tickets = []; // key = normalized ticket, value = ['status' => ..., 'prize' => ...]
    $has_used         = false;

    if ( ! empty( $existing_rows ) ) {
        foreach ( $existing_rows as $row ) {
            $num    = (float) $row['ticket_number'];
            $key    = tcf_normalize_ticket_key( $num );
            $status = $row['status'];
            $prize  = $row['prize'];

            $existing_tickets[ $key ] = [
                'status' => $status,
                'prize'  => $prize,
            ];

            if ( $status === 'reserved' || $status === 'sold' ) {
                $has_used = true;
            }
        }
    }

    // --- 4) Strategy: full rebuild vs incremental ---

    if ( empty( $existing_rows ) || ! $has_used ) {
        // Case 1: no tickets or none reserved/sold -> safe to nuke & rebuild
        $wpdb->delete(
            $table,
            [
                'product_id'   => $product_id,
                'variation_id' => $variation_id,
            ],
            [ '%d', '%d' ]
        );

        $insert_values = [];
        foreach ( $desired_tickets as $key => $info ) {
            $number = $info['number'];
            $prize  = $info['prize'];

            $insert_values[] = $wpdb->prepare(
                "(%d, %d, %f, 'available', %s, NULL, NULL, NULL, NULL)",
                $product_id,
                $variation_id,
                $number,
                $prize
            );
        }

        if ( ! empty( $insert_values ) ) {
            $sql = "INSERT INTO $table 
                    (product_id, variation_id, ticket_number, status, prize, order_id, user_id, reserved_at, sold_at) 
                    VALUES " . implode( ',', $insert_values );
            $wpdb->query( $sql );
        }

        return;
    }

    // Case 2: there ARE reserved/sold tickets -> don't delete, only add/update

    $insert_values = [];
    $updates       = [];

    foreach ( $desired_tickets as $key => $info ) {
        $number = $info['number'];
        $prize  = $info['prize'];

        if ( ! isset( $existing_tickets[ $key ] ) ) {
            // New ticket number – insert as available
            $insert_values[] = $wpdb->prepare(
                "(%d, %d, %f, 'available', %s, NULL, NULL, NULL, NULL)",
                $product_id,
                $variation_id,
                $number,
                $prize
            );
        } else {
            // Ticket exists; maybe update prize on available ones
            $existing = $existing_tickets[ $key ];
            if ( $existing['status'] === 'available' && $existing['prize'] !== $prize ) {
                $updates[] = [
                    'number' => $number,
                    'prize'  => $prize,
                ];
            }
        }
    }

    // Insert new tickets for this (product_id, variation_id)
    if ( ! empty( $insert_values ) ) {
        $sql = "INSERT IGNORE INTO $table 
                (product_id, variation_id, ticket_number, status, prize, order_id, user_id, reserved_at, sold_at) 
                VALUES " . implode( ',', $insert_values );
        $wpdb->query( $sql );
    }

    // Update prizes on existing available tickets
    foreach ( $updates as $u ) {
        $wpdb->update(
            $table,
            [ 'prize' => $u['prize'] ],
            [
                'product_id'   => $product_id,
                'variation_id' => $variation_id,
                'ticket_number'=> $u['number'],
                'status'       => 'available',
            ],
            [ '%s' ],
            [ '%d', '%d', '%f', '%s' ]
        );
    }
}



if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) {

    function get_orders_ids_by_products($products,$order_status = array( 'wc-completed','wc-processing','wc-on-hold','processing','completed')){
    global $wpdb;

    $results = $wpdb->get_col("
        SELECT order_items.order_id
        FROM {$wpdb->prefix}woocommerce_order_items as order_items
        LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta as order_item_meta ON order_items.order_item_id = order_item_meta.order_item_id
        LEFT JOIN {$wpdb->posts} AS posts ON order_items.order_id = posts.ID
        WHERE posts.post_type = 'shop_order'
        AND posts.post_status IN ( '" . implode( "','", $order_status ) . "' )
        AND order_items.order_item_type = 'line_item'
        AND order_item_meta.meta_key = '_product_id'
        AND order_item_meta.meta_value in (".implode(",",$products).")
		order by posts.post_date desc, order_items.order_id asc
    ");
	error_log($wpdb->last_query);
    return array_unique($results);

}
function get_count_by_products($products, $order_status = ['wc-completed','wc-processing','wc-on-hold']) {
    global $wpdb;

    $results = $wpdb->get_var("
        SELECT COUNT(DISTINCT order_items.order_item_id)
        FROM {$wpdb->prefix}woocommerce_order_items AS order_items
        LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS product_meta 
            ON order_items.order_item_id = product_meta.order_item_id AND product_meta.meta_key = '_product_id'
        LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS qty_meta 
            ON order_items.order_item_id = qty_meta.order_item_id AND qty_meta.meta_key = '_qty'
        LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS refund_qty_meta 
            ON order_items.order_item_id = refund_qty_meta.order_item_id AND refund_qty_meta.meta_key = '_refund_qty'
        LEFT JOIN {$wpdb->posts} AS posts 
            ON order_items.order_id = posts.ID
        WHERE posts.post_type = 'shop_order'
          AND posts.post_status IN ('" . implode("','", array_map('esc_sql', $order_status)) . "')
          AND order_items.order_item_type = 'line_item'
          AND product_meta.meta_value IN (" . implode(',', array_map('intval', $products)) . ")
          AND (
              refund_qty_meta.meta_value IS NULL
              OR CAST(refund_qty_meta.meta_value AS UNSIGNED) < 1
          )
    ");

    return (int) $results;
}

function get_total_sold_by_product_id( $product_id ) {
    global $wpdb;

    $total = $wpdb->get_var( $wpdb->prepare("
        SELECT SUM(oi_qty.meta_value) as total_sold
        FROM {$wpdb->prefix}woocommerce_order_items oi
        JOIN {$wpdb->prefix}woocommerce_order_itemmeta oi_pid 
            ON oi.order_item_id = oi_pid.order_item_id AND oi_pid.meta_key = '_product_id'
        JOIN {$wpdb->prefix}woocommerce_order_itemmeta oi_qty 
            ON oi.order_item_id = oi_qty.order_item_id AND oi_qty.meta_key = '_qty'
        JOIN {$wpdb->prefix}posts p 
            ON oi.order_id = p.ID
        WHERE (p.post_type = 'shop_order' or p.post_type = 'shop_order_refund')
          AND p.post_status IN ('wc-completed', 'wc-processing','wc-on-hold')
          AND oi_pid.meta_value = %d
    ", $product_id ) );
    return intval($total);
}

    
	
add_action('woocommerce_checkout_create_order_line_item', 'add_prize_to_order_item', 10, 4);

function add_prize_to_order_item($item, $cart_item_key, $values, $order) {
    // Add prize meta if it exists
    if (isset($values['prize'])) {
        $item->add_meta_data('prize', $values['prize']);
    }
}
add_action('woocommerce_checkout_process', 'randomizePriceBeforePayment', 10);

function randomizePriceBeforePayment() {
    $items = WC()->cart->get_cart();
    if (empty($items)) {
        return;
    }

    // Get the first item's details
    $first_item = reset($items);
    $product_id = $first_item['data']->get_id();
    $top_price = $first_item['data']->get_price();
    
    // Get product meta data
    $product_meta = [
        'even' => get_post_meta($product_id, 'onlyeven', true) ?? '',
        'increment' => get_post_meta($product_id, 'increment', true),
        'rounds' => get_post_meta($product_id, 'rounds', true) ?: 1,
        'discount' => get_post_meta($product_id, 'discount', true) ?: '',
        'byprizes' => get_post_meta($product_id, 'byprizes', true) ?: '',
        'prizes' => get_post_meta($product_id, 'prizes', true) ?: '',
		'buy_now_price' => get_post_meta($product_id,'buy_now_price',true) ?? 199
    ];

    if ($product_meta['byprizes'] === 'yes') {
        handle_prize_based_pricing($items, $product_id, $product_meta['prizes'],$top_price, $product_meta);
    } else {
        handle_random_pricing($items, $product_id, $top_price, $product_meta);
    }

    // Apply discount if specified
    if (!empty($product_meta['discount'])) {
        WC()->cart->apply_coupon($product_meta['discount']);
    }
}
function handle_prize_based_pricing($items, $product_id, $prizes_string,$top_price,$meta) {
    $prizes = explode(',', $prizes_string);
    if (empty($prizes)) {
        return;
    }
    $random_array = generate_price_array($top_price, $meta);
	$orders = get_orders_ids_by_products([$product_id]);
	$count = null;
	if($meta['increment'] > 0){
		$random_array = remove_used_prices($orders, $random_array);
	}else{
		$count = get_count_by_products([$product_id]) ?? 0;
		// 			$random_array = array_splice($random_array,0,count(get_total_sold_by_product_id($product_id)));
	}
	$prize_numbers = json_decode(get_post_meta($product_id,'prize_numbers',true),true);
    foreach ($items as $cart_item_key => $item) {
		$buy_highest_ticket = $item['_buy_highest_ticket'] ?? false;
				if($buy_highest_ticket){
					$price = max($random_array);
					error_log("highest".$price);

					$rand = array_search($price,$random_array);
				}else{
        $rand = array_rand($random_array);
				}
		if($count){
			$count++;
			$prize = $prize_numbers[$count] ?? null;
		}else{
			$prize = $prize_numbers[$random_array[$rand]] ?? null;
		}
        // Store the prize in the cart item for later use during checkout
        
        if($prize){
        	WC()->cart->cart_contents[$cart_item_key]['prize'] = $prize;
			if($count){
				unset($prize_numbers[$count]);

			}else{
				
			unset($prize_numbers[$random_array[$rand]]);
			unset($random_array[$random_index]);
			}
	
		}
		$buy_now = $item['_buy_now'] ?? false;
		if(!$count){
			if($buy_now){
				//get buy now price from 
				$buy_now_price = $meta['buy_now_price'];
				$item['data']->set_price($buy_now_price);
				WC()->session->set('ticket_price' . $cart_item_key, $random_array[$rand]);

	// 			$item['data']->update_meta_data('ticket_price',$random_array[$rand]);
			}else{
				
			$item['data']->set_price($random_array[$rand]);
			
			}
		}
    }
	
    // Update remaining prizes
    $new_prizes = array_values($prize_numbers);
    update_post_meta($product_id, 'prizes', implode(',', $new_prizes));
	update_post_meta($product_id, 'prize_numbers', json_encode($prize_numbers));

}

function handle_random_pricing($items, $product_id, $top_price, $meta) {
    $random_array = generate_price_array($top_price, $meta);
    
    // Remove prices that are already used in existing orders
    $orders = get_orders_ids_by_products([$product_id]);
    if (!empty($orders)) {
        $random_array = remove_used_prices($orders, $random_array);
    }

    // Assign random prices to items
    foreach ($items as $cart_item_key=>$item) {
        if (empty($random_array)) {
            break;
        }
		$buy_highest_ticket = $item['_buy_highest_ticket'] ?? false;
		if($buy_highest_ticket){
			$price = max($random_array);
			error_log("highest".$price);
			$random_index = array_search($price,$random_array);
		}else{
			$random_index = array_rand($random_array);

		}
        $random_price = $random_array[$random_index];
        unset($random_array[$random_index]);
		$buy_now = $item['_buy_now'];
		if($buy_now){
			//get buy now price from 
			error_log("BUY NOW PRICE".$meta['buy_now_price']);
			$buy_now_price = $meta['buy_now_price'];
			$item['data']->set_price($buy_now_price);
			WC()->session->set('ticket_price' . $cart_item_key, $random_price);
		}else{
			if($increment > 0){
        $item['data']->set_price($random_price);
			}
		}
        // Store the random price in the cart item for later use
    }
}

function generate_price_array($top_price, $meta) {
    $random_array = [];
    if($meta['increment'] > 0){
		for ($q = 0; $q < $meta['rounds']; $q++) {
			for ($i = $meta['increment']; $i <= $top_price; $i += $meta['increment']) {
// 				if ($meta['even'] && $meta['even'] === 'yes' && $i % 2 !== 0) {
// 					continue;
// 				}
				$random_array[] = $i;
			}
		}
	}else{
		for ($q = 1; $q < $meta['rounds']; $q++) {
			if ($meta['even'] === 'yes' && $i % 2 !== 0) {
				continue;
			}
			$random_array[] = $q;
			
		}
	}
	
    return $random_array;
}

function remove_used_prices($orders, $random_array) {
    foreach ($orders as $order_id) {
        $order = wc_get_order($order_id);
        foreach ($order->get_items() as $item_id => $item) {
			$total = $item->get_meta('ticket_price');
			if(!$total){
            	$total = $item->get_subtotal();
			}
            $item_total_refunded = $order->get_total_refunded_for_item($item_id);
            $net_total = $total - $item_total_refunded;
            
            $key = array_search($net_total, $random_array);
            if ($key !== false) {
                unset($random_array[$key]);
            }
        }
    }
    
    return array_values($random_array);
}
    // add_action( 'woocommerce_thankyou', 'bbloomer_redirectcustom');
    // function bbloomer_redirectcustom( $order_id ){
    //     $order = wc_get_order( $order_id );
    //     $url = '/';
    //     if ( ! $order->has_status( 'failed' ) ) {
    //         wp_safe_redirect( $url );
    //         exit;
    //     }
    // }
    // Display admin product custom setting field(s)
add_action('woocommerce_product_options_general_product_data', 'woocommerce_product_custom_fields');
function woocommerce_product_custom_fields() {
    global $product_object;

    echo '<div class=" product_custom_field ">';
    $values = $product_object->get_meta('onlyeven');
	    $increment = $product_object->get_meta('increment');
    $rounds = $product_object->get_meta('rounds');
	    $discount = $product_object->get_meta('discount');
	    $cause = $product_object->get_meta('cause');
	    $subdomain = $product_object->get_meta('subdomain');
	    $byprizes = $product_object->get_meta('byprizes');
	    $prizes = $product_object->get_meta('prizes');
	    $goal = $product_object->get_meta('goal');
$prize_numbers = $product_object->get_meta('prize_numbers');
	$buy_now_button = $product_object->get_meta('buy_now_button');
	$buy_now_price = $product_object->get_meta('buy_now_price');
$show_ticket_sold_thermometer = $product_object->get_meta('show_ticket_sold_thermometer');
	    woocommerce_wp_checkbox( array( 
        'id'          => 'byprizes',
        'label'       => __('Prizes?', 'woocommerce'),
		'value' => $byprizes,
	    'wrapper_class' => '', 

    ) );
	woocommerce_wp_textarea_input(array(
		'id' => 'prizes',
		'label' => __('Prizes','woocommerce'),
		'value'=> empty($prizes) ? "" : $prizes
	));
    // Custom Product Text Field
    woocommerce_wp_checkbox( array( 
        'id'          => 'onlyeven',
        'label'       => __('Only Sell Even Numbers', 'woocommerce'),
		'value' => $values,
	    'wrapper_class' => '', 

    ) );
woocommerce_wp_text_input(array(
		'id' => 'increment',
		'data_type'=>'decimal',
		'label' => __('Increment by','woocommerce'),
		'value'=> $increment
	));
    woocommerce_wp_text_input(array(
		'id' => 'rounds',
		'data_type'=>'number',
		'label' => __('Rounds: ','woocommerce'),
		'value'=> empty($rounds) ? 1 : $rounds
	));
	 woocommerce_wp_text_input(array(
		'id' => 'discount',
		'data_type'=>'text',
		'label' => __('Discount: ','woocommerce'),
		'value'=> empty($discount) ? "" : $discount
	));
	 woocommerce_wp_text_input(array(
		'id' => 'subdomain',
		'data_type'=>'text',
		'label' => __('Subdomain: ','woocommerce'),
		'value'=> empty($subdomain) ? "" : $subdomain
	));
	 woocommerce_wp_text_input(array(
		'id' => 'cause',
		'data_type'=>'text',
		'label' => __('Cause: ','woocommerce'),
		'value'=> empty($cause) ? "" : $cause
	));
		 woocommerce_wp_text_input(array(
		'id' => 'goal',
		'data_type'=>'text',
		'label' => __('Goal: ','woocommerce'),
		'value'=> empty($goal) ? "" : $goal
	));
	 woocommerce_wp_text_input(array(
		'id' => 'prize_numbers',
		'data_type'=>'text',
		'label' => __('Prize numbers: ','woocommerce'),
		'value'=> empty($prize_numbers) ? "" : $prize_numbers
	));
	 woocommerce_wp_checkbox( array( 
        'id'          => 'buy_now_button',
        'label'       => __('Show buy now button', 'woocommerce'),
		'value' => $buy_now_button,
	    'wrapper_class' => '', 

    ) );
	 woocommerce_wp_text_input(array(
		'id' => 'buy_now_price',
		'data_type'=>'text',
		'label' => __('Buy Now Price: ','woocommerce'),
		'value'=> empty($buy_now_price) ? "" : $buy_now_price
	));
	 woocommerce_wp_checkbox( array( 
        'id'          => 'show_ticket_sold_thermometer',
        'label'       => __('Show Ticket Sold Thermometer', 'woocommerce'),
		'value' => $show_ticket_sold_thermometer,
	    'wrapper_class' => '', 

    ) );
	
    echo '</div>';
}

// Save admin product custom setting field(s) values
add_action('woocommerce_admin_process_product_object', 'woocommerce_product_onlyeven_save');
function woocommerce_product_onlyeven_save( $product ) {
//     if ( isset($_POST['onlyeven']) ) {
        $product->update_meta_data( 'onlyeven', isset( $_POST['onlyeven'] ) ? 'yes' : 'no' );
//     }
// 	if ( isset($_POST['increment']) ) {
        $product->update_meta_data( 'increment', isset( $_POST['increment'] ) ? $_POST['increment'] : 2 );
//     }
$product->update_meta_data( 'rounds', isset( $_POST['rounds'] ) ? $_POST['rounds'] : 1 );
$product->update_meta_data( 'discount', isset( $_POST['discount'] ) ? $_POST['discount'] : "" );
$product->update_meta_data( 'cause', isset( $_POST['cause'] ) ? $_POST['cause'] : "" );
$product->update_meta_data( 'subdomain', isset( $_POST['subdomain'] ) ? $_POST['subdomain'] : "" );
$product->update_meta_data( 'byprizes', isset( $_POST['byprizes'] ) ? 'yes' : 'no' );
$product->update_meta_data( 'prizes', isset( $_POST['prizes'] ) ? $_POST['prizes'] : "" );
$product->update_meta_data( 'goal', isset( $_POST['goal'] ) ? $_POST['goal'] : "0" );
	$product->update_meta_data( 'prize_numbers', isset( $_POST['prize_numbers'] ) ? stripslashes($_POST['prize_numbers']) : "" );
$product->update_meta_data( 'buy_now_button', isset( $_POST['buy_now_button'] ) ? "yes" : "no" );
	$product->update_meta_data( 'buy_now_price', isset( $_POST['buy_now_price'] ) ? $_POST['buy_now_price'] : "" );
	$product->update_meta_data( 'show_ticket_sold_thermometer', isset( $_POST['show_ticket_sold_thermometer'] ) ? 'yes' : "no" );


}

// Singleton accessor
function tcf_ticket_engine() {
    static $instance = null;
    if ( $instance === null ) {
        $instance = new TCF_Ticket_Engine();
    }
    return $instance;
}

// 1) Before totals: assign ticket_number once + apply price to ALL products
add_action( 'woocommerce_before_calculate_totals', function( $cart ) {
    if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
        return;
    }
    if ( ! $cart instanceof WC_Cart ) {
        return;
    }

    tcf_ticket_engine()->process_cart( $cart );
}, 10, 1 );

// 2) Copy ticket_number and prize into order item meta
add_action( 'woocommerce_checkout_create_order_line_item', function( $item, $cart_item_key, $values, $order ) {
    if ( ! empty( $values['ticket_number'] ) ) {
        $item->add_meta_data( 'ticket_number', $values['ticket_number'], true );
    }
    if ( ! empty( $values['prize'] ) ) {
        $item->add_meta_data( 'prize', $values['prize'], true );
    }
}, 10, 4 );


// 3) Copy ticket_number and prize into order item meta
add_action( 'woocommerce_checkout_create_order_line_item', function( $item, $cart_item_key, $values, $order ) {
    if ( ! empty( $values['ticket_number'] ) ) {
        $item->add_meta_data( 'ticket_number', $values['ticket_number'], true );
    }
    if ( ! empty( $values['prize'] ) ) {
        $item->add_meta_data( 'prize', $values['prize'], true );
    }
}, 10, 4 );


function api_get_scratched_tickets($data) {
	$cause = $data['cause'] ?? -1;
	$subdomain = $data['subdomain'] ?? -1;

	if ($subdomain == -1) {
		return;
	}

	// Get matching products
	$product = get_product_by_metas($subdomain,$cause);

// 	if ($product->get_id()) {
// 		return ['error' => $product];
// 	}

	$product_id = $product->get_id();

	// Get settings
	$increment = (float) get_post_meta($product_id, 'increment', true);
	$rounds    = (int) get_post_meta($product_id, 'rounds', true);
	$topPrice  = (float) get_post_meta($product_id, '_price', true);
	$even  = get_post_meta($product_id, 'onlyeven', true);

	$randomArray = [];

		if ($increment > 0) {
			for ($q = 0; $q < $rounds; $q++) {
				for ($i = $increment; $i <= $topPrice; $i += $increment) {
					if ($even === "yes" && $i % 2 !== 0) continue;
					$randomArray[] = round($i, 2);
				}
			}
		} else {
			// Use rounds as the number of slots (1 to rounds)
			for ($i = 1; $i <= $rounds; $i++) {
				$randomArray[] = $i;
			}
		}


	// Build tickets and remove used ones
	$tickets = [];
	$orders = get_orders_ids_by_products([$product_id]);

	foreach ($orders as $order_id) {
		$order = wc_get_order($order_id);
		if (!$order) continue;

		foreach ($order->get_items() as $item_id => $item) {
			$subtotal = $item->get_subtotal();
			$refunded = $order->get_total_refunded_for_item($item_id);

			if ($subtotal <= 0 || $refunded >= $subtotal) continue;

			$real_total = $subtotal - $refunded;
			if ($real_total <= 0) continue;

			$ticket_price = (float) $item->get_meta('ticket_price');
			$prize        = $item->get_meta('prize');

			// Use either real total or ticket price if they match a remaining available ticket
			foreach ([$real_total, $ticket_price] as $value) {
				$key = array_search($value, $randomArray);
				if ($key !== false) {
					unset($randomArray[$key]);

					$tickets[] = [
						'created_at'   => $order->get_date_created()->format('Y-m-d g:ia'),
						'first_name'   => $order->get_billing_first_name(),
						'last_name'    => $order->get_billing_last_name(),
						'amount'       => $real_total,
						'ticket_price' => $ticket_price,
						'prize'        => $prize,
					];
					break; // Only use the first match (prevents double-adding)
				}
			}
		}
	}

	return [
		'taken'     => $tickets,
		'orders'=>$orders,
		'available' => array_values($randomArray),
		'product'   => $product_id,
		'subdomain' => $subdomain . '/' . $cause
	];
}

add_action( 'rest_api_init', function () {
  register_rest_route( 'scratched-tickets', '/(?P<subdomain>[a-zA-Z0-9-]+)/(?P<cause>[a-zA-Z0-9-]+)', array(
    'methods' => 'GET',
    'callback' => 'api_get_scratched_tickets',
  ) );
} );
function get_orders_by_author_id($vendor_id){
	$default = array(
	'posts_per_page'   => -1,
	'author' => $vendor_id,
	'orderby'          => 'date',
	'order'            => 'DESC',
	'post_type'        => 'shop_order',
	'post_status'      => array('wc-processing', 'wc-completed'),
	'fields'           => 'ids',
    );
	$query = new WP_Query($default);
	return $query->get_posts();
}
 
}
/**
 * Handle a custom 'customvar' query var to get products with the 'customvar' meta.
 * @param array $query - Args for WP_Query.
 * @param array $query_vars - Query vars from WC_Product_Query.
 * @return array modified $query
 */
function handle_custom_query_var( $query, $query_vars ) {
	if ( ! empty( $query_vars['cause'] ) ) {
		$query['meta_query'][] = array(
			'key' => 'cause',
			'value' => esc_attr( $query_vars['cause'] ),
		);
	}
		if ( ! empty( $query_vars['subdomain'] ) ) {
			$query['meta_query'][] = array(
			'key' => 'subdomain',
			'value' => esc_attr( $query_vars['subdomain'] ),
		);
		}


	return $query;
}
add_filter( 'woocommerce_product_data_store_cpt_get_products_query', 'handle_custom_query_var', 10, 2 );
function api_pick_winner($request) {
	$subdomain = $request['subdomain'] ?? '';
	$cause = $request['cause'] ?? '';
	$prize_name = $request->get_param('prize_name');
	$include_winners = $request->get_param('include_winners');
	if (!$subdomain || !$cause) {
		return "No subdomain or cause provided";
	}
// 	error_log(json_encode($request));
// 		error_log(json_encode($_POST));

$product = get_product_by_metas($subdomain,$cause);


	$product_id = $product->get_id();

	$order_ids = get_orders_ids_by_products([$product_id]);

	if (empty($order_ids)) {
		return "No orders found for this product.";
	}
	$existing_pairs = [];
	if(!$include_winners){
	global $wpdb;
	$winners_table = $wpdb->prefix . 'scratch_off_winners';

	// Get existing winners (order_id + item_id)
	$existing_winners = $wpdb->get_results($wpdb->prepare("
		SELECT order_id, item_id FROM $winners_table WHERE product_id = %d
	", $product_id), ARRAY_A);

	$existing_pairs = array_map(function($row) {
		return $row['order_id'] . ':' . $row['item_id'];
	}, $existing_winners);
	}
	$tickets = [];
	date_default_timezone_set("America/New_York");
	foreach ($order_ids as $order_id) {
		$order = wc_get_order($order_id);
		if (!$order) continue;

		foreach ($order->get_items() as $item_id => $item) {
			$pair_key = $order_id . ':' . $item_id;
			if (in_array($pair_key, $existing_pairs)) {
				continue; // This ticket has already won
			}

			$subtotal = $item->get_subtotal();
			$refunded = $order->get_total_refunded_for_item($item_id);

			if ($subtotal <= 0 || $refunded >= $subtotal) {
				continue; // Skip fully refunded
			}

			$real_total = $subtotal - $refunded;

			$tickets[] = [
				'order_id'    => $order_id,
				'item_id'     => $item_id,
				'first_name'  => $order->get_billing_first_name(),
				'last_name'   => $order->get_billing_last_name(),
				'email'       => $order->get_billing_email(),
				'amount'      => $real_total,
				'ticket_price'=> $item->get_meta('ticket_price'),
				'created_at'  => $order->get_date_created()->format('m/d g:ia'),
			];
		}
	}

	if (empty($tickets)) {
		return "No valid (non-refunded and not-already-picked) tickets found.";
	}

	$winner_index = array_rand($tickets);
	$winner = $tickets[$winner_index];
// 	return [$product_id, $winner['order_id'], $prize ?? null, $winner['item_id']];

	// Save to DB including item_id
	$id = add_winner_to_db($product_id, (int)$winner['order_id'], $prize_name, $winner['item_id']);
	$winner['id'] = $id;
	$winner['prize'] = $prize_name;
	$winner['created_at'] = date("n/j g:ia");
	return $winner;
}

function add_winner_to_db($product_id,$order_id,$prize,$item_id){
	global $wpdb;
	$table = $wpdb->prefix.'scratch_off_winners';
	$row = $wpdb->insert($table,array(
		'created_at' => current_time('mysql'),
		'product_id'=> $product_id,
		'order_id'=> $order_id,
		'prize' => $prize,
		'item_id'=>$item_id
	));
	if($wpdb->last_error){
		return ['error'=>$wpdb->last_error];
	}
	return $wpdb->insert_id;
}
function api_get_winners($request){
	$subdomain = $request['subdomain'];
	$cause = $request['cause'];

	if (!$subdomain || !$cause) {
		return "No subdomain or cause provided";
	}

	$product = get_product_by_metas($subdomain,$cause);


	$product_id = $product->get_id();

	global $wpdb;
	$winners_table = $wpdb->prefix . 'scratch_off_winners';
	$posts_table = $wpdb->prefix . 'posts';
	$postmeta_table = $wpdb->prefix . 'postmeta';
	$orderitemmeta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';

	$date_format = '%c/%e %l:%i%p';
	// Get winners and join with order (post) and order meta to get name and email
	$results = $wpdb->get_results($wpdb->prepare("
		SELECT w.*, 
				LOWER(DATE_FORMAT(w.created_at, %s)) as created_at,
		       MAX(CASE WHEN pm.meta_key = '_billing_first_name' THEN pm.meta_value END) as first_name,
		       MAX(CASE WHEN pm.meta_key = '_billing_last_name' THEN pm.meta_value END) as last_name,
		       MAX(CASE WHEN pm.meta_key = '_billing_email' THEN pm.meta_value END) as email,
			   CONCAT(w.prize,'(#',COALESCE(oim.meta_value,oim2.meta_value),')') as prize
		FROM $winners_table w
		INNER JOIN $posts_table p ON p.ID = w.order_id AND p.post_type = 'shop_order'
		LEFT JOIN $postmeta_table pm ON pm.post_id = p.ID
		LEFT JOIN $orderitemmeta_table oim on oim.order_item_id = w.item_id and oim.meta_key = 'ticket_price'
		LEFT JOIN $orderitemmeta_table oim2 on oim2.order_item_id = w.item_id and oim2.meta_key = '_line_subtotal'

		WHERE w.product_id = %d
		GROUP BY w.id
	", $date_format,$product_id));
	return $results;
}
function delete_winner_by_id(WP_REST_Request $request) {
  global $wpdb;
  $id = intval($request->get_param('id'));

  $table = $wpdb->prefix . 'scratch_off_winners';
  $deleted = $wpdb->delete($table, ['id' => $id], ['%d']);

  if ($deleted === false) {
    return new WP_REST_Response(['error' => 'Failed to delete winner'], 500);
  }

  if ($deleted === 0) {
    return new WP_REST_Response(['message' => 'Winner not found'], 404);
  }

  return new WP_REST_Response(['message' => 'Winner deleted successfully','success'=> true], 200);
}
function api_get_tickets($data) {
	$cause = $data['cause'] ?? -1;
	$subdomain = $data['subdomain'] ?? -1;
	$team = $data['team'] ?? null;
	if ($subdomain == -1) {
		return;
	}

	// Get matching products
	$product = get_product_by_metas($subdomain,$cause);

// 	if ($product->get_id()) {
// 		return ['error' => $product];
// 	}

	$product_id = $product->get_id();

	// Get settings


	// Build tickets and remove used ones
	$tickets = [];
	$orders = get_orders_ids_by_products([$product_id]);

	foreach ($orders as $order_id) {
		$order = wc_get_order($order_id);
		if (!$order) continue;

		foreach ($order->get_items() as $item_id => $item) {
			$subtotal = $item->get_subtotal();
			$refunded = $order->get_total_refunded_for_item($item_id);

			if ($subtotal <= 0 || $refunded >= $subtotal) continue;

			$real_total = $subtotal - $refunded;
			if ($real_total <= 0) continue;

			$ticket_price = (float) $item->get_meta('ticket_price');
			$prize        = $item->get_meta('prize');

			// Use either real total or ticket price if they match a remaining available ticket
				$team_id = $order->get_meta('team');
				if(!$team or $team == $team_id){
					$tickets[] = [
						'created_at'   => $order->get_date_created()->getTimestamp() * 1000,
						'first_name'   => $order->get_billing_first_name(),
						'last_name'    => $order->get_billing_last_name(),
						'team' => $order->get_meta('team'),
						'team_name' => $order->get_meta('team_name'),
						'key' => $item_id
					];
				}
				
				
			
		}
	}

	return $tickets;
}
function api_total_tickets_sold($data){
	$cause = $data['cause'] ?? -1;
	$subdomain = $data['subdomain'] ?? -1;
	$product = get_product_by_metas($subdomain,$cause);
	if(!$product){
		return null;
	}
	$product_id = $product->get_id();
	$show_ticket_sold_thermometer = $product->get_meta('show_ticket_sold_thermometer') == "yes";
	if(!$show_ticket_sold_thermometer){
		return null;
	}
// 	$orders = get_orders_ids_by_product_id([$product_id]);

    // Calculate total tickets sold
    $total_sold = get_total_sold_by_product_id($product_id);
    $goal = $product->get_stock_quantity() + $total_sold;
	return [
		'total' => $total_sold,
		'goal' => $goal
	];
}
add_action( 'rest_api_init', function () {
    
    // Route with team
    register_rest_route( 's4c/v1/tickets', '/(?P<subdomain>[a-zA-Z0-9-]+)/(?P<cause>[a-zA-Z0-9-]+)/(?P<team>[a-zA-Z0-9-]+)', array(
        'methods'  => 'GET',
        'callback' => 'api_get_tickets',
		'permission_callback' => 'custom_api_requires_authenticated_user',

		
    ) );

    // Route without team
    register_rest_route( 's4c/v1/tickets', '/(?P<subdomain>[a-zA-Z0-9-]+)/(?P<cause>[a-zA-Z0-9-]+)', array(
        'methods'  => 'GET',
        'callback' => 'api_get_tickets',
		        'permission_callback' => 'custom_api_requires_authenticated_user',

    ) );
	register_rest_route( 's4c/v1/total', '/(?P<subdomain>[a-zA-Z0-9-]+)/(?P<cause>[a-zA-Z0-9-]+)', array(
        'methods'  => 'GET',
        'callback' => 'api_total_tickets_sold',
		        'permission_callback' => 'custom_api_requires_authenticated_user',

    ) );
	
});
add_action( 'rest_api_init', function () {
  register_rest_route( 'pick_winner', '/(?P<subdomain>[a-zA-Z0-9-]+)/(?P<cause>[a-zA-Z0-9-]+)', array(
    'methods' => 'POST',
    'callback' => 'api_pick_winner',
  ) );
} );
add_action( 'rest_api_init', function () {
  register_rest_route( 'delete_winner', '/(?P<subdomain>[a-zA-Z0-9-]+)/(?P<cause>[a-zA-Z0-9-]+)', array(
    'methods' => 'POST',
    'callback' => 'delete_winner_by_id',
  ) );
} );
add_action( 'rest_api_init', function () {
  register_rest_route( 'get_winners', '/(?P<subdomain>[a-zA-Z0-9-]+)/(?P<cause>[a-zA-Z0-9-]+)', array(
    'methods' => 'GET',
    'callback' => 'api_get_winners',
  ) );
} );
