# API Commerce Layer Integration

A PHP library that streamlines communication between the [Commerce Layer](https://commercelayer.io) platform and the [`garethhudson07/api`](https://github.com/garethhudson07/api) toolkit. It packages a configured HTTP client, a JSON:API aware query builder, repository abstractions, caching helpers, and optional Laravel bindings so you can focus on modelling your business logic instead of wiring requests.

## Table of contents
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Quick start](#quick-start)
- [Core components](#core-components)
  - [CommerceLayer client](#commercelayer-client)
  - [Query builder](#query-builder)
  - [Repositories](#repositories)
  - [Record helpers](#record-helpers)
  - [Schema meta properties](#schema-meta-properties)
  - [Caching](#caching)
  - [Laravel integration](#laravel-integration)
  - [System status monitor](#system-status-monitor)
- [Error handling](#error-handling)
- [Testing](#testing)
- [Contributing](#contributing)
- [License](#license)

## Features
- **Dedicated HTTP client** that encapsulates authentication headers, JSON:API defaults, logging hooks, and request level options tailored to Commerce Layer endpoints.
- **Fluent query builder** for composing Commerce Layer filters, includes, sparse fieldsets, pagination, and sorting using a familiar chainable API.
- **Repository abstraction** that wraps CRUD access with default constraints, eager loading, cache integration, and payload preparation.
- **Cache handler** with PSR-16 support that can memoise both direct client calls and higher level queries.
- **Laravel service provider** offering container bindings, configuration publishing, automatic token management, and an artisan cache management command.

## Requirements
- PHP 8.1 or higher.
- Composer with the ability to install `garethhudson07/api`, `guzzlehttp/guzzle`, `nesbot/carbon`, and PSR logging & caching interfaces.
- (Optional) Laravel 11+ for the provided service provider and artisan command.

## Installation
Install the package via Composer:

```bash
composer require oilstone/api-commerce-layer-integration
```

### Laravel
When using Laravel the service provider will be auto-discovered. Publish the configuration file if you need to customise connection settings:

```bash
php artisan vendor:publish --provider="Oilstone\ApiCommerceLayerIntegration\Integrations\Laravel\ServiceProvider" --tag=config
```

This will place `config/commerce-layer.php` in your application so you can set environment variables such as API URLs, OAuth client credentials, scopes, and cache defaults.

## Configuration
Create a Commerce Layer integration by providing:

- **API base URL** (e.g. `https://{organisation}.commercelayer.io/api`).
- **OAuth access token** or, in Laravel, the client credentials used to fetch one automatically.
- **Optional logging** channel and cache handler for diagnostics and performance.

When not using Laravel you are responsible for managing token lifetimes and instantiating the cache handler if desired. The examples below demonstrate the manual approach.

## Quick start
```php
use GuzzleHttp\Client as HttpClient;
use Oilstone\ApiCommerceLayerIntegration\Clients\CommerceLayer;
use Oilstone\ApiCommerceLayerIntegration\Repository;

$http = new HttpClient();
$client = new CommerceLayer(
    $http,
    'https://your-organisation.commercelayer.io/api',
    'your-access-token'
);

$orders = (new Repository('orders'))
    ->setClient($client)
    ->setDefaultIncludes(['customer', 'line_items'])
    ->get([
        ['status', '=', 'placed'],
        ['number', 'like', 'UK%'],
    ]);

$firstOrder = (new Repository('orders'))
    ->setClient($client)
    ->find('order-id-123');
```

## Core components
### CommerceLayer client
The `Clients\CommerceLayer` class wraps a `GuzzleHttp\Client` instance and automatically:

- Applies Commerce Layer JSON:API headers and bearer token authentication.
- Exposes CRUD helpers (`listResources`, `retrieve`, `create`, `update`, `delete`).
- Provides optional request logging and integrates with the query cache handler.

Each call accepts request-specific options (headers, query overrides, or logging flags) which are merged with sensible defaults.

The access token can be a string or a closure. A closure is called with whether to force a refresh (`true` after a 401 response, which is then retried once) and the request's `timeout` and `connect_timeout` options, so it can bound its own token request:

```php
$client = new CommerceLayer($http, $apiUrl, function (bool $forceRefresh, array $timeouts) {
    // Fetch or reuse a token, passing $timeouts to the OAuth request
});
```

### Query builder
`Query` offers a fluent interface for constructing JSON:API compliant requests:

- `where`, `orWhere`, and collection helpers (`whereIn`, `whereNotIn`, etc.) compile into Commerce Layer filter parameters.
- `with` registers relationship includes; `select` applies sparse fieldsets.
- A `fields[...]` parameter is only sent for a resource once fields have been selected for it. Without a selection, Commerce Layer returns full records, includes and all.
  - `select(['coupon_code'])` restricts the primary resource. The identifier is added for you, and so is each included relationship's name so its linkage still comes back: with `line_items.sku` included this sends `fields[orders]=id,coupon_code,line_items`.
  - `select(['line_items.quantity'])` or `with('line_items:quantity,metadata')` restricts that relationship only. Nested includes are added in the same way, so `line_items.quantity` plus an include of `line_items.sku` sends `fields[line_items]=quantity,sku`.
  - `select([])` clears the selection and goes back to full records. Field lists given through `with('relationship:field,field')` are kept.
  - A field belongs to the last relationship in its path: `line_items.sku.code` selects `code` on `sku`.
- `fields[...]` is keyed by resource type, so a relationship's field list is keyed by the relationship's type. The package ships types for the relationships whose name differs from their type ([listed below](#default-relationship-types)), so `with('customer:email')` sends `fields[customers]=email`. A relationship that isn't mapped is keyed by its own name, which is right whenever the name and type match (`line_items`, `shipments`).
  - Add or override types with `setRelationshipTypes()` on the query or repository (or `relationshipTypes()` on an API resource loader resource). Your entries are merged over the defaults, and win where both name a relationship:

    ```php
    $repository->setRelationshipTypes([
        'loyalty_card' => 'gift_cards', // add one the defaults don't cover
        'item' => 'skus',               // override a default
        'customer' => 'customer',       // map to itself to key by its own name
    ]);
    ```

  - A polymorphic relationship (`null` in the map) never gets a field list, so its records come back in full. If its parent is restricted, its name is still added to the parent's field list so the linkage comes back.
  - Relationships that share a type share one field list, because JSON:API allows only one `fields[...]` per type. That includes a relationship sharing the primary resource's type, so restricting either restricts both. Includes are added to a restricted type's list whichever relationship of that type they're included from, so `with('default_shipping_method:name')` plus an include of `shipments.shipping_method.shipping_zone` sends `fields[shipping_methods]=name,shipping_zone`.
- Pagination via `limit`/`offset` is converted into `page[size]` and `page[number]` values.
- Supports retrieving the first record, fetching by id, and generating cache keys for PSR-16 integration.

#### Default relationship types
`RelationshipTypes::DEFAULTS` was taken from the type definitions in `@commercelayer/sdk` 8.1.0. It covers the relationships of coupons, coupon codes, SKU list and free gift/shipping promotion rules and promotions, inventory models and stock locations, line items, markets, orders, prices, price lists and frequency tiers, shipments, shipping methods, SKUs, SKU lists and their items, stock items and reservations, and wire transfers. Relationships whose name matches their type are left out.

<details>
<summary>Show the 66 relationships</summary>

| Relationship | Type | On |
|---|---|---|
| `adjustment` | `adjustments` | line_items |
| `available_customer_payment_sources` | `customer_payment_sources` | orders |
| `available_free_bundles` | `bundles` | orders |
| `available_free_skus` | `skus` | orders |
| `available_payment_methods` | `payment_methods` | orders |
| `available_payment_settings` | polymorphic (`null`) | orders |
| `available_shipping_methods` | `shipping_methods` | shipments |
| `base_price_list` | `price_lists` | markets |
| `billing_address` | `addresses` | orders |
| `bundle` | `bundles` | line_items |
| `coupon_codes_promotion_rule` | `coupon_codes_promotion_rules` | free_shipping_promotions, free_gift_promotions |
| `coupon_recipient` | `coupon_recipients` | coupons |
| `custom_promotion_rule` | `custom_promotion_rules` | free_shipping_promotions, free_gift_promotions |
| `customer` | `customers` | orders, sku_lists |
| `customer_group` | `customer_groups` | markets |
| `default_payment_method` | `payment_methods` | orders, markets |
| `default_shipping_method` | `shipping_methods` | orders, markets |
| `delivery_lead_time` | `delivery_lead_times` | shipments |
| `delivery_lead_time_for_shipment` | `delivery_lead_times` | shipping_methods |
| `discount_engine` | `talon_one_accounts` | markets |
| `discount_engine_item` | `discount_engine_items` | orders |
| `geocoder` | polymorphic (`null`) | markets |
| `gift_card` | `gift_cards` | line_items |
| `inventory_model` | `inventory_models` | markets, inventory_stock_locations |
| `inventory_stock_location` | `inventory_stock_locations` | shipments |
| `item` | polymorphic (`null`) | line_items |
| `jwt_customer` | `customers` | prices, skus |
| `jwt_markets` | `markets` | prices, skus |
| `jwt_stock_locations` | `stock_locations` | prices, skus |
| `line_item` | `line_items` | stock_reservations |
| `market` | `markets` | orders, shipping_methods, free_shipping_promotions, free_gift_promotions |
| `merchant` | `merchants` | markets |
| `order` | `orders` | line_items, shipments, stock_reservations, wire_transfers |
| `order_amount_promotion_rule` | `order_amount_promotion_rules` | free_shipping_promotions, free_gift_promotions |
| `order_factories` | polymorphic (`null`) | orders |
| `order_subscription` | `order_subscriptions` | orders |
| `order_validation_rules` | `billing_info_validation_rules` | markets |
| `origin_address` | `addresses` | shipments |
| `payment_method` | `payment_methods` | orders, line_items |
| `payment_source` | polymorphic (`null`) | orders |
| `payment_transactions` | polymorphic (`null`) | orders |
| `pickup` | `easypost_pickups` | shipments |
| `price` | `prices` | price_frequency_tiers |
| `price_list` | `price_lists` | markets, prices |
| `price_tiers` | polymorphic (`null`) | prices |
| `promotion` | polymorphic (`null`) | coupon_codes_promotion_rules, sku_list_promotion_rules |
| `promotion_rule` | `coupon_codes_promotion_rules` | coupons |
| `promotion_rules` | polymorphic (`null`) | free_shipping_promotions, free_gift_promotions |
| `reserved_stock` | `reserved_stocks` | stock_items, stock_reservations |
| `shipment` | `shipments` | line_items |
| `shipping_address` | `addresses` | orders, shipments |
| `shipping_category` | `shipping_categories` | shipments, shipping_methods, skus |
| `shipping_method` | `shipping_methods` | shipments |
| `shipping_method_tiers` | `shipping_weight_tiers` | shipping_methods |
| `shipping_zone` | `shipping_zones` | shipping_methods |
| `sku` | `skus` | line_items, prices, sku_list_items, stock_items, stock_reservations |
| `sku_list` | `sku_lists` | sku_list_items, sku_list_promotion_rules, free_shipping_promotions, free_gift_promotions |
| `sku_list_promotion_rule` | `sku_list_promotion_rules` | free_shipping_promotions, free_gift_promotions |
| `stock_item` | `stock_items` | stock_reservations |
| `stock_line_item` | `stock_line_items` | stock_reservations |
| `stock_location` | `stock_locations` | shipments, shipping_methods, stock_items, inventory_stock_locations |
| `stock_transfer` | `stock_transfers` | stock_reservations |
| `store` | `stores` | orders |
| `subscription_model` | `subscription_models` | markets |
| `tax_calculator` | polymorphic (`null`) | markets |
| `transactions` | polymorphic (`null`) | orders |

</details>

### Repositories
`Repository` encapsulates common patterns when working with a specific Commerce Layer resource:

- Configure defaults for constraints, includes, identifier field, and payload values when instantiating or via setters, plus relationship types for sparse fieldsets via `setRelationshipTypes()`.
- Generate new `Query` instances with defaults applied and layer in ad-hoc options (conditions, includes, sorting, pagination, cache options).
- Convenience methods for `find`, `findOrFail`, `get`, `getById`, `create`, `update`, and `delete`.
- Automatic cache handler propagation to the underlying client when provided.

### Record helpers
Use `Record::make()` or `RecordCollection::make()` to wrap JSON:API payloads in lightweight value objects with helper accessors for attributes, relationships, and metadata.

### Schema meta properties
When loading schema definitions through the bundled API integration you can mark individual properties with `meta` flags to tailor how payloads are transformed before requests are sent or after responses are received. The table below summarises the supported keys and the behaviour they unlock:

| Meta key | Effect |
| --- | --- |
| `isMetadata` | Treats the property as part of the Commerce Layer `metadata` object so it is automatically included when building sparse fieldsets and skipped when preparing write payloads. |
| `validationOnly` | Excludes the property from transformed payloads entirely so it can exist purely for local validation rules. |
| `isRelation` | Signals a relationship field that should be ignored when building attribute payloads and defaults. |
| `calculated` | Prevents the property from being sent back to the API because its value is computed by Commerce Layer. |
| `readonly` / `isReadonly` | Skips the property during reverse transformation unless values are forced (e.g. via `forceReverse`). |
| `default` | Supplies a fallback value (or resolver callback) that is merged into outgoing payloads when no explicit value is provided. |
| `fixed` | Always injects the provided value (or resolver callback result), overriding request data and bypassing `readonly` checks. |
| `delimited` | Converts between delimited strings and arrays when transforming responses and requests. |
| `beforeTransform` / `afterTransform` | Callbacks that run before or after a value is normalised during response transformation. |
| `beforeReverse` / `afterReverse` | Callbacks that run before or after a value is converted back to request format. |

Callbacks receive the property definition and, when applicable, the source attributes so you can derive contextual values. Combining these meta flags allows you to model complex behaviours such as computed defaults, coercing list fields, or ensuring metadata is always available without leaking into write operations.

### Caching
`Cache\QueryCacheHandler` implements query-level caching using a PSR-16 cache store:

- Generates namespaced cache keys and supports TTL configuration.
- Offers opt-in request logging and the ability to skip retrieval (useful for console operations).
- Integrates seamlessly with both `CommerceLayer` and `Query` to reduce duplicate API calls.

### Laravel integration
If you are building a Laravel application:

- The service provider binds the query cache handler and client into the container, handling token retrieval and caching automatically.
- Publish the configuration to adjust URLs, credentials, logging, and cache TTLs.
- OAuth token requests use the calling request's `timeout` and `connect_timeout` when it sets them, and otherwise `auth_timeout` (`COMMERCE_LAYER_AUTH_TIMEOUT`, default 10 seconds) and `auth_connect_timeout` (`COMMERCE_LAYER_AUTH_CONNECT_TIMEOUT`, default 5 seconds).
- Use the `commerce-layer:cache:clear` command to flush cached query results or invalidate entries for specific records.
- Console command behaviour is now exposed through framework-agnostic services (`Services\ClearCacheService`, `Services\DeleteDraftCartService`, `Services\DeleteStaleDraftCartsService`, and `Services\DeleteSkuService`) so you can trigger the same workflows directly without relying on Laravel console integration.

### System status monitor
`Integrations\SystemStatus\CommerceLayerMonitor` is a health check for [`oilstone/system-status`](https://github.com/oilstone/system-status), which is optional:

```bash
composer require oilstone/system-status:^2.0.0-beta.3
```

The monitor lists a single record of a resource through the `CommerceLayer` client. It uses the client's cached access token but bypasses the query cache, so every check reaches the API. It is named "Commerce Layer" and rated optimal under 1 second, acceptable under 3 seconds and degraded beyond that. It reports the resource's record count as metadata, keyed by the resource name.

| Option | Purpose |
| --- | --- |
| `resource` | The resource to list (default `markets`). The client's access token must be able to read it. |
| `timeout` | Seconds for each request (default 5) |
| `connect_timeout` | Seconds to establish each connection (default 3) |

The usual system-status options, such as `name` and `thresholds`, apply too.

Both timeouts are passed to the client's token resolver, so fetching or refreshing the access token is bounded as well. The limits apply to each request, and a check whose token is rejected makes up to three: the listing, the token refresh and the retry.

When system-status is installed, the Laravel service provider registers the monitor as the `commerce_layer` type, built with the container's `CommerceLayer` client. Use it in the `monitors` section of `config/system-status.php`:

```php
'monitors' => [
    'services' => [
        ['type' => 'commerce_layer', 'resource' => 'skus', 'timeout' => 3],
    ],
],
```

Or as a watch's `monitor`:

```php
'watches' => [
    'definitions' => [
        'commerce-layer' => [
            'monitor' => ['type' => 'commerce_layer'],
            'failures' => 3,
            'handler' => App\Watches\CommerceLayerDown::class,
        ],
    ],
],
```

Without Laravel, register the type with a closure that passes your client:

```php
use Oilstone\ApiCommerceLayerIntegration\Integrations\SystemStatus\CommerceLayerMonitor;
use Oilstone\SystemStatus\SystemStatus;

$status = (new SystemStatus())
    ->extend('commerce_layer', fn (array $config) => new CommerceLayerMonitor($config, $client))
    ->add(['type' => 'commerce_layer', 'resource' => 'markets'], 'services');
```

## Error handling
All client requests raise a `CommerceLayerException` when the API responds with a non-2xx status. The exception surfaces the HTTP status code and any JSON:API error payloads for richer debugging.

Additional exceptions (such as `ObjectNotSpecifiedException` or `RecordNotFoundException`) help identify misconfigured repositories or missing records.

## Testing
Validate the package using the provided Composer scripts:

```bash
composer validate
find src -name "*.php" -print0 | xargs -0 -n1 php -l
composer test
```

These commands ensure the manifest is consistent, that all PHP files pass syntax checks, and that the PHPUnit suite passes. CI runs `composer validate --strict` and `composer test`.

## Contributing
Pull requests are welcome! Please ensure that new features include appropriate documentation and remain consistent with the existing architecture. Run the testing commands above before submitting changes.

## License
This package is open-sourced software licensed under the [MIT license](LICENSE).
