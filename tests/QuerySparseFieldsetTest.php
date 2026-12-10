<?php

namespace Oilstone\ApiCommerceLayerIntegration\Tests;

use GuzzleHttp\Client;
use Oilstone\ApiCommerceLayerIntegration\Clients\CommerceLayer;
use Oilstone\ApiCommerceLayerIntegration\Integrations\Api\Bridge\Query as BridgeQuery;
use Oilstone\ApiCommerceLayerIntegration\Integrations\Api\Repository as ApiRepository;
use Oilstone\ApiCommerceLayerIntegration\Query;
use Oilstone\ApiCommerceLayerIntegration\RelationshipTypes;
use Oilstone\ApiCommerceLayerIntegration\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuerySparseFieldsetTest extends TestCase
{
    public function test_no_select_and_no_includes_sends_no_fieldsets(): void
    {
        $this->assertSame([], $this->fieldParameters($this->query()));
    }

    public function test_includes_without_a_selection_send_no_fieldsets(): void
    {
        $query = $this->query()
            ->with('line_items.sku')
            ->with('line_items.item');

        $this->assertSame([], $this->fieldParameters($query));
        $this->assertSame('line_items.sku,line_items.item', $query->parameters()['include']);
    }

    public function test_selected_primary_fields_get_the_identifier_and_include_names(): void
    {
        $query = $this->query()
            ->with('line_items.sku')
            ->select(['coupon_code']);

        $this->assertSame([
            'fields[orders]' => 'id,coupon_code,line_items',
        ], $this->fieldParameters($query));
    }

    public function test_selected_relationship_fields_get_nested_include_names(): void
    {
        $query = $this->query()
            ->with('line_items.sku')
            ->select(['coupon_code', 'line_items.quantity']);

        $this->assertSame([
            'fields[orders]' => 'id,coupon_code,line_items',
            'fields[line_items]' => 'quantity,sku',
        ], $this->fieldParameters($query));
    }

    public function test_include_field_list_restricts_only_that_relationship(): void
    {
        $query = $this->query()->with('line_items:quantity,metadata');

        $this->assertSame([
            'fields[line_items]' => 'quantity,metadata',
        ], $this->fieldParameters($query));
    }

    public function test_selecting_only_relationship_fields_leaves_the_primary_resource_unrestricted(): void
    {
        $query = $this->query()->select(['line_items.quantity']);

        $this->assertSame([
            'fields[line_items]' => 'quantity',
        ], $this->fieldParameters($query));
    }

    public function test_empty_select_clears_the_selection(): void
    {
        $query = $this->query()
            ->with('line_items.sku')
            ->select(['coupon_code', 'line_items.quantity'])
            ->select([]);

        $this->assertSame([], $this->fieldParameters($query));
    }

    public function test_empty_select_keeps_fields_from_include_syntax(): void
    {
        $query = $this->query()
            ->with('line_items:quantity,metadata')
            ->select(['coupon_code'])
            ->select([]);

        $this->assertSame([
            'fields[line_items]' => 'quantity,metadata',
        ], $this->fieldParameters($query));
    }

    public function test_custom_identifier_is_added_when_fields_are_selected(): void
    {
        $query = $this->query()
            ->setIdentifier('number')
            ->select(['status']);

        $this->assertSame([
            'fields[orders]' => 'number,status',
        ], $this->fieldParameters($query));
    }

    public function test_custom_identifier_alone_does_not_restrict_fields(): void
    {
        $query = $this->query(identifier: 'number')->setIdentifier('code');

        $this->assertSame([], $this->fieldParameters($query));
    }

    public function test_an_identifier_already_selected_keeps_its_position(): void
    {
        $query = $this->query()->select(['status', 'id']);

        $this->assertSame([
            'fields[orders]' => 'status,id',
        ], $this->fieldParameters($query));
    }

    public function test_bridge_select_of_default_fields(): void
    {
        $query = $this->query()->with('customer');

        (new BridgeQuery($query))->select(['number', 'status', 'coupon_code', 'metadata', 'id']);

        $this->assertSame([
            'fields[orders]' => 'number,status,coupon_code,metadata,id,customer',
        ], $this->fieldParameters($query));
    }

    public function test_bridge_empty_select_requests_all_fields(): void
    {
        $query = $this->query()->with('customer');

        (new BridgeQuery($query))->select([]);

        $this->assertSame([], $this->fieldParameters($query));
    }

    public function test_unmapped_relationships_are_keyed_by_their_name(): void
    {
        $query = $this->query()->with('line_items:quantity')->with('loyalty_card:number');

        $this->assertSame([
            'fields[line_items]' => 'quantity',
            'fields[loyalty_card]' => 'number',
        ], $this->fieldParameters($query));
    }

    public function test_default_relationship_types_apply_without_an_app_map(): void
    {
        $query = $this->query()
            ->with('customer:email')
            ->with('market.price_list:currency_code')
            ->with('line_items.item:code')
            ->select(['line_items.quantity']);

        $this->assertSame([
            'fields[customers]' => 'email',
            'fields[price_lists]' => 'currency_code',
            'fields[line_items]' => 'quantity,item',
        ], $this->fieldParameters($query));
    }

    public function test_app_relationship_types_win_over_the_defaults(): void
    {
        $query = $this->query()
            ->setRelationshipTypes([
                'customer' => 'customer',
                'market' => null,
                'item' => 'skus',
            ])
            ->with('customer:email')
            ->with('market:name')
            ->with('line_items.item:code')
            ->with('billing_address:city');

        $this->assertSame([
            'fields[customer]' => 'email',
            'fields[skus]' => 'code',
            'fields[addresses]' => 'city',
        ], $this->fieldParameters($query));
    }

    public function test_the_defaults_cover_the_documented_examples(): void
    {
        $this->assertSame('customers', RelationshipTypes::DEFAULTS['customer']);
        $this->assertSame('addresses', RelationshipTypes::DEFAULTS['billing_address']);
        $this->assertSame('skus', RelationshipTypes::DEFAULTS['sku']);
        $this->assertNull(RelationshipTypes::DEFAULTS['item']);
        $this->assertNull(RelationshipTypes::DEFAULTS['payment_source']);
        $this->assertArrayNotHasKey('line_items', RelationshipTypes::DEFAULTS);
    }

    public function test_mapped_relationships_are_keyed_by_their_resource_type(): void
    {
        $query = $this->query()
            ->setRelationshipTypes(['customer' => 'customers'])
            ->with('customer:email')
            ->select(['number', 'customer.status']);

        $this->assertSame([
            'fields[orders]' => 'id,number,customer',
            'fields[customers]' => 'email,status',
        ], $this->fieldParameters($query));
    }

    public function test_relationships_sharing_a_type_share_one_field_list(): void
    {
        $query = $this->query()
            ->setRelationshipTypes(['billing_address' => 'addresses', 'shipping_address' => 'addresses'])
            ->with('billing_address:city')
            ->with('shipping_address:zip_code');

        $this->assertSame([
            'fields[addresses]' => 'city,zip_code',
        ], $this->fieldParameters($query));
    }

    public function test_a_relationship_sharing_the_primary_type_shares_its_field_list(): void
    {
        $query = $this->query()
            ->setRelationshipTypes(['parent_order' => 'orders'])
            ->with('parent_order:status')
            ->select(['number']);

        $this->assertSame([
            'fields[orders]' => 'id,number,status,parent_order',
        ], $this->fieldParameters($query));
    }

    public function test_includes_under_a_restricted_type_are_added_whichever_relationship_restricted_it(): void
    {
        $query = $this->query()
            ->with('default_shipping_method:name')
            ->with('shipments.shipping_method.shipping_zone');

        $this->assertSame([
            'fields[shipping_methods]' => 'name,shipping_zone',
        ], $this->fieldParameters($query));
    }

    public function test_a_relationship_restricting_the_primary_type_keeps_primary_linkage_and_identifier(): void
    {
        $query = $this->query()
            ->setRelationshipTypes(['parent_order' => 'orders'])
            ->with('parent_order:status')
            ->with('line_items.sku');

        $this->assertSame([
            'fields[orders]' => 'id,status,parent_order,line_items',
        ], $this->fieldParameters($query));
    }

    public function test_nested_include_names_are_added_under_the_parent_type(): void
    {
        $query = $this->query()
            ->setRelationshipTypes(['customer' => 'customers'])
            ->with('customer.customer_group')
            ->select(['customer.email']);

        $this->assertSame([
            'fields[customers]' => 'email,customer_group',
        ], $this->fieldParameters($query));
    }

    public function test_polymorphic_relationships_never_get_a_field_list(): void
    {
        $query = $this->query()
            ->setRelationshipTypes(['item' => null])
            ->with('line_items.item:code')
            ->with('line_items.item.prices')
            ->select(['line_items.quantity', 'item.name']);

        $this->assertSame([
            'fields[line_items]' => 'quantity,item',
        ], $this->fieldParameters($query));
    }

    public function test_selected_field_belongs_to_the_last_relationship_in_its_path(): void
    {
        $query = $this->query()
            ->setRelationshipTypes(['sku' => 'skus'])
            ->with('line_items.sku')
            ->select(['line_items.sku.code']);

        $this->assertSame([
            'fields[skus]' => 'code',
        ], $this->fieldParameters($query));
    }

    public function test_repositories_pass_relationship_types_to_their_queries(): void
    {
        $types = ['customer' => 'customers', 'item' => null];

        $base = (new Repository('orders', client: new RecordingClient()))->setRelationshipTypes($types);
        $api = (new ApiRepository('orders', new RecordingClient()))->setRelationshipTypes($types);

        $this->assertSame($types, $base->newQuery()->getRelationshipTypes());
        $this->assertSame($types, $api->repository()->newQuery()->getRelationshipTypes());
    }

    public static function executionMethods(): array
    {
        return [
            'get' => ['get'],
            'first' => ['first'],
            'find' => ['find'],
        ];
    }

    #[DataProvider('executionMethods')]
    public function test_get_first_and_find_send_the_same_fieldsets(string $method): void
    {
        $client = new RecordingClient();

        $build = fn () => (new TestQuery('orders', $client))
            ->with('line_items.sku')
            ->select(['coupon_code', 'line_items.quantity']);

        $method === 'find' ? $build()->find('abc') : $build()->{$method}();

        $this->assertSame([
            'fields[orders]' => 'id,coupon_code,line_items',
            'fields[line_items]' => 'quantity,sku',
        ], $this->onlyFieldParameters($client->lastParameters));

        $unselected = new RecordingClient();
        $query = (new TestQuery('orders', $unselected))->with('line_items.sku');
        $method === 'find' ? $query->find('abc') : $query->{$method}();

        $this->assertSame([], $this->onlyFieldParameters($unselected->lastParameters));
    }

    protected function query(string $identifier = 'id'): TestQuery
    {
        return new TestQuery('orders', new RecordingClient(), $identifier);
    }

    protected function fieldParameters(TestQuery $query): array
    {
        return $this->onlyFieldParameters($query->parameters());
    }

    protected function onlyFieldParameters(array $parameters): array
    {
        return array_filter(
            $parameters,
            static fn (string $key) => str_starts_with($key, 'fields['),
            ARRAY_FILTER_USE_KEY,
        );
    }
}

class TestQuery extends Query
{
    public function parameters(): array
    {
        return $this->buildParameters();
    }
}

class RecordingClient extends CommerceLayer
{
    public array $lastParameters = [];

    public function __construct()
    {
        parent::__construct(new Client(), 'https://example.test', 'token');
    }

    public function listResources(string $resource, array $parameters = [], array $options = []): array
    {
        $this->lastParameters = $parameters;

        return ['data' => []];
    }

    public function retrieve(string $resource, string $id, array $parameters = [], array $options = []): array
    {
        $this->lastParameters = $parameters;

        return ['data' => null];
    }
}
