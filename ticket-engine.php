<?php
if ( ! class_exists( 'TCF_Ticket_Engine' ) ) {

    class TCF_Ticket_Engine {

        /**
         * Main entry point: process all items in the cart.
         * - Reserve a ticket_number (+ prize) once per cart line
         * - Apply the correct price for that line
         */
        public function process_cart( WC_Cart $cart ) {
            $meta_cache = [];

            foreach ( $cart->get_cart() as $cart_item_key => $item ) {
                $product_id   = $item['product_id']   ?? null;
				$variation_id = $item['variation_id'] ?? 0;
                if ( ! $product_id ) {
                    continue;
                }
				$ticket_owner_id = $variation_id ?: 0;
                // 1) Reserve ticket if not yet assigned
              	if ( empty( $item['_ticket_assigned'] ) ) {
					$reserved = $this->reserve_ticket_for_cart_item( $product_id, $ticket_owner_id, $item );

					if ( $reserved === null ) {
						wc_add_notice( __( 'No tickets available for this tier.', 'tcf' ), 'error' );
						continue;
					}

					WC()->cart->cart_contents[ $cart_item_key ]['ticket_number']    = $reserved['ticket_number'];
					WC()->cart->cart_contents[ $cart_item_key ]['prize']            = $reserved['prize'];
					WC()->cart->cart_contents[ $cart_item_key ]['_ticket_assigned'] = true;
				}

                // 2) Apply pricing based on ticket_number + product meta
                $meta_key = $product_id . ':' . $ticket_owner_id;
				if ( ! isset( $meta_cache[ $meta_key ] ) ) {
					$meta_cache[ $meta_key ] = $this->get_product_ticket_meta( $product_id, $ticket_owner_id );
				}
				$meta = $meta_cache[ $meta_key ];

				$this->apply_price_to_cart_item( $cart_item_key, $meta );
                // 3) Optional: apply product-level discount coupon
                if ( ! empty( $meta['discount'] ) ) {
                    WC()->cart->apply_coupon( $meta['discount'] );
                }
            }
        }

        /**
         * Reserve a ticket row in the DB for this product and cart item.
         * Returns ['ticket_number' => float, 'prize' => string|null] or null if none available.
         */
        public function reserve_ticket_for_cart_item( $product_id, $ticket_owner_id, $cart_item ) {
			global $wpdb;
			$table = $wpdb->prefix . 'tcf_tickets';

			$buy_highest = $cart_item['_buy_highest_ticket'] ?? false;
			$user_id     = get_current_user_id();

			$order_clause = $buy_highest
				? 'ORDER BY ticket_number DESC'
				: 'ORDER BY RAND()';

			// 1) Pick an available ticket for THIS product + variation
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT ticket_number, prize
					 FROM $table
					 WHERE product_id = %d
					   AND variation_id = %d
					   AND status = 'available'
					 $order_clause
					 LIMIT 1",
					$product_id,
					$ticket_owner_id
				),
				ARRAY_A
			);

			if ( empty( $row ) ) {
				return null;
			}

			$ticket_number = $row['ticket_number'];
			$prize         = $row['prize'];

			// 2) Reserve atomically
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE $table
					 SET status = 'reserved',
						 user_id = %d,
						 reserved_at = NOW()
						 WHERE product_id = %d
						   AND variation_id = %d
						   AND ticket_number = %s
						   AND status = 'available'",
						$user_id,
						$product_id,
						$ticket_owner_id,
						$ticket_number
					)
				);

				if ( $updated === 0 ) {
					return $this->reserve_ticket_for_cart_item( $product_id, $ticket_owner_id, $cart_item );
				}

				return [
					'ticket_number' => (float) $ticket_number,
					'prize'         => $prize,
				];
			}


        /**
         * Get all ticket-related meta for this product.
         * - max_ticket_value is only for display/fallback; the table is the real source of tickets.
         */
        public function get_product_ticket_meta( $product_id, $ticket_owner_id = 0 ) {
			// ticket_owner_id == variation_id or 0
			$meta_source_id = $ticket_owner_id ?: $product_id;

			$product       = wc_get_product( $meta_source_id );
			$product_price = $product ? (float) $product->get_price() : 0;

			$max_ticket_value = get_post_meta( $meta_source_id, 'max_ticket_value', true );
			if ( $max_ticket_value === '' || $max_ticket_value === null ) {
				$max_ticket_value = $product_price;
			}

			return [
				'max_ticket_value'   => (float) $max_ticket_value,
				'fixed_ticket_price' => get_post_meta( $meta_source_id, 'fixed_ticket_price', true ),
				'buy_now_price'      => get_post_meta( $meta_source_id, 'buy_now_price', true ),
				'discount'           => get_post_meta( $meta_source_id, 'discount', true ) ?: '',
				'byprizes'           => get_post_meta( $meta_source_id, 'byprizes', true ) ?: '',
			];
		}


        /**
         * Apply the correct price to this cart line based on:
         * - ticket_number (from reservation)
         * - _buy_now flag
         * - product meta fixed_ticket_price / buy_now_price
         */
        public function apply_price_to_cart_item( $cart_item_key, $meta ) {
            if ( empty( WC()->cart->cart_contents[ $cart_item_key ] ) ) {
                return;
            }

            $cart_item = WC()->cart->cart_contents[ $cart_item_key ];

            if ( empty( $cart_item['ticket_number'] ) ) {
                return;
            }

            $ticket_number = (float) $cart_item['ticket_number'];
            $buy_now       = $cart_item['_buy_now'] ?? false;

            // 1) Buy-now override
            if ( $buy_now && $meta['buy_now_price'] !== '' && $meta['buy_now_price'] !== null ) {
                $price = (float) $meta['buy_now_price'];

                $cart_item['data']->set_price( $price );
                WC()->cart->cart_contents[ $cart_item_key ] = $cart_item;

                // Track the original ticket_number separately if you want
                WC()->session->set( 'ticket_price' . $cart_item_key, $ticket_number );
                return;
            }

            // 2) Fixed-price mode
            if ( $meta['fixed_ticket_price'] !== '' && $meta['fixed_ticket_price'] !== null ) {
                $price = (float) $meta['fixed_ticket_price'];

                $cart_item['data']->set_price( $price );
                WC()->cart->cart_contents[ $cart_item_key ] = $cart_item;
                return;
            }

            // 3) Random-price mode: price == ticket_number
            $cart_item['data']->set_price( $ticket_number );
            WC()->cart->cart_contents[ $cart_item_key ] = $cart_item;
        }
    }
}
