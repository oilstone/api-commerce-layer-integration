<?php

namespace Oilstone\ApiCommerceLayerIntegration;

/**
 * Default resource types for Commerce Layer relationships whose name differs from their type,
 * keyed by relationship name. Query uses them to key fields[...] parameters, and merges an
 * app's own map over them (see Query::setRelationshipTypes()).
 *
 * null marks a polymorphic relationship, which is never given a field list.
 *
 * Taken from the type definitions in @commercelayer/sdk 8.1.0, for the relationships of:
 * coupons, coupon_codes_promotion_rules, free_gift_promotions, free_shipping_promotions,
 * inventory_models, inventory_stock_locations, line_items, markets, orders,
 * price_frequency_tiers, price_lists, prices, shipments, shipping_methods, sku_list_items,
 * sku_list_promotion_rules, sku_lists, skus, stock_items, stock_reservations and wire_transfers.
 * Relationships whose name already matches their type (line_items, shipments, ...) are left out.
 */
final class RelationshipTypes
{
    /**
     * @var array<string, string|null>
     */
    public const DEFAULTS = [
        'adjustment'                         => 'adjustments',
        'available_customer_payment_sources' => 'customer_payment_sources',
        'available_free_bundles'             => 'bundles',
        'available_free_skus'                => 'skus',
        'available_payment_methods'          => 'payment_methods',
        'available_payment_settings'         => null,
        'available_shipping_methods'         => 'shipping_methods',
        'base_price_list'                    => 'price_lists',
        'billing_address'                    => 'addresses',
        'bundle'                             => 'bundles',
        'coupon_codes_promotion_rule'        => 'coupon_codes_promotion_rules',
        'coupon_recipient'                   => 'coupon_recipients',
        'custom_promotion_rule'              => 'custom_promotion_rules',
        'customer'                           => 'customers',
        'customer_group'                     => 'customer_groups',
        'default_payment_method'             => 'payment_methods',
        'default_shipping_method'            => 'shipping_methods',
        'delivery_lead_time'                 => 'delivery_lead_times',
        'delivery_lead_time_for_shipment'    => 'delivery_lead_times',
        'discount_engine'                    => 'talon_one_accounts',
        'discount_engine_item'               => 'discount_engine_items',
        'geocoder'                           => null,
        'gift_card'                          => 'gift_cards',
        'inventory_model'                    => 'inventory_models',
        'inventory_stock_location'           => 'inventory_stock_locations',
        'item'                               => null,
        'jwt_customer'                       => 'customers',
        'jwt_markets'                        => 'markets',
        'jwt_stock_locations'                => 'stock_locations',
        'line_item'                          => 'line_items',
        'market'                             => 'markets',
        'merchant'                           => 'merchants',
        'order'                              => 'orders',
        'order_amount_promotion_rule'        => 'order_amount_promotion_rules',
        'order_factories'                    => null,
        'order_subscription'                 => 'order_subscriptions',
        'order_validation_rules'             => 'billing_info_validation_rules',
        'origin_address'                     => 'addresses',
        'payment_method'                     => 'payment_methods',
        'payment_source'                     => null,
        'payment_transactions'               => null,
        'pickup'                             => 'easypost_pickups',
        'price'                              => 'prices',
        'price_list'                         => 'price_lists',
        'price_tiers'                        => null,
        'promotion'                          => null,
        'promotion_rule'                     => 'coupon_codes_promotion_rules',
        'promotion_rules'                    => null,
        'reserved_stock'                     => 'reserved_stocks',
        'shipment'                           => 'shipments',
        'shipping_address'                   => 'addresses',
        'shipping_category'                  => 'shipping_categories',
        'shipping_method'                    => 'shipping_methods',
        'shipping_method_tiers'              => 'shipping_weight_tiers',
        'shipping_zone'                      => 'shipping_zones',
        'sku'                                => 'skus',
        'sku_list'                           => 'sku_lists',
        'sku_list_promotion_rule'            => 'sku_list_promotion_rules',
        'stock_item'                         => 'stock_items',
        'stock_line_item'                    => 'stock_line_items',
        'stock_location'                     => 'stock_locations',
        'stock_transfer'                     => 'stock_transfers',
        'store'                              => 'stores',
        'subscription_model'                 => 'subscription_models',
        'tax_calculator'                     => null,
        'transactions'                       => null,
    ];
}
