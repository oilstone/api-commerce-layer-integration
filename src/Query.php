<?php

namespace Oilstone\ApiCommerceLayerIntegration;

use Api\Exceptions\InvalidQueryArgumentsException;
use Oilstone\ApiCommerceLayerIntegration\Cache\QueryCacheHandler;
use Oilstone\ApiCommerceLayerIntegration\Clients\CommerceLayer;
use Oilstone\ApiCommerceLayerIntegration\Exceptions\ObjectNotSpecifiedException;

class Query
{
    protected string $resource;

    protected CommerceLayer $client;

    protected string $identifier;

    protected array $fields = [];

    protected array $relationshipFields = [];

    protected array $relationshipFieldsFromIncludes = [];

    /**
     * The app's resource types for relationships whose name differs from their type, keyed by
     * relationship name. They are merged over RelationshipTypes::DEFAULTS, and win where both
     * name a relationship. A null type marks a polymorphic relationship, which is never given a
     * field list.
     *
     * @var array<string, string|null>
     */
    protected array $relationshipTypes = [];

    protected array $includes = [];

    protected array $conditions = [];

    protected array $orders = [];

    protected ?int $limit = null;

    protected ?int $offset = null;

    protected ?QueryCacheHandler $cacheHandler = null;

    protected array $cacheOptions = [];

    protected array $lastResponse = [];

    public function __construct(string $resource, CommerceLayer $client, string $identifier = 'id')
    {
        $this->resource = $resource;
        $this->client = $client;
        $this->identifier = $identifier;
        $this->fields = [];
        $this->relationshipFields = [];
        $this->relationshipFieldsFromIncludes = [];
    }

    public static function make(string $resource, CommerceLayer $client, string $identifier = 'id'): static
    {
        return new static($resource, $client, $identifier);
    }

    public function getObject(): ?string
    {
        return $this->resource;
    }

    public function setObject(string $resource): static
    {
        $this->resource = $resource;

        return $this;
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function setIdentifier(string $identifier): static
    {
        $this->identifier = $identifier;

        return $this;
    }

    public function setCacheHandler(QueryCacheHandler $handler): static
    {
        $this->cacheHandler = $handler;

        return $this;
    }

    /**
     * Set the app's relationship types. They are merged over RelationshipTypes::DEFAULTS, and win
     * where both name a relationship. To key a relationship by its own name instead of a default
     * type, map it to itself.
     *
     * @param  array<string, string|null>  $types  Relationship name => resource type, or null for a polymorphic relationship.
     */
    public function setRelationshipTypes(array $types): static
    {
        $this->relationshipTypes = $types;

        return $this;
    }

    /**
     * The app's relationship types, without the defaults.
     */
    public function getRelationshipTypes(): array
    {
        return $this->relationshipTypes;
    }

    /**
     * The defaults the app's relationship types are merged over.
     *
     * @return array<string, string|null>
     */
    protected function defaultRelationshipTypes(): array
    {
        return RelationshipTypes::DEFAULTS;
    }

    public function setCacheOptions(array $options): static
    {
        $this->cacheOptions = $options;

        return $this;
    }

    public function with(string $relationship): static
    {
        $relationship = trim($relationship);

        if ($relationship === '') {
            return $this;
        }

        [$relationship, $fields] = $this->parseInclude($relationship);

        if ($relationship === '') {
            return $this;
        }

        $this->includes[] = $relationship;
        $this->addRelationshipFields($relationship, $fields, true);

        return $this;
    }

    public function select(array|string $fields): static
    {
        $this->resetSelection();

        $fields = is_array($fields)
            ? $fields
            : array_map('trim', explode(',', (string) $fields));

        foreach ($fields as $field) {
            $this->addFieldFromSelection($field);
        }

        return $this;
    }

    protected function resetSelection(): void
    {
        $preservedRelationshipFields = $this->relationshipFieldsFromIncludes;

        $this->fields = [];
        $this->relationshipFields = [];

        foreach ($preservedRelationshipFields as $relationship => $fields) {
            $this->addRelationshipFields($relationship, $fields);
        }
    }

    protected function addRelationshipFields(string $relationship, array $fields, bool $trackIncludes = false): void
    {
        $normalisedRelationship = $this->normaliseRelationshipKey($relationship);

        foreach ($fields as $field) {
            $this->relationshipFields[$normalisedRelationship][] = $field;

            if ($trackIncludes) {
                $this->relationshipFieldsFromIncludes[$relationship][] = $field;
            }
        }
    }

    protected function normaliseRelationshipKey(string $relationship): string
    {
        $segments = array_values(array_filter(array_map('trim', explode('.', $relationship))));

        if ($segments === []) {
            return $relationship;
        }

        return (string) array_pop($segments);
    }

    public function where(...$arguments): static
    {
        return $this->addCondition('and', ...$arguments);
    }

    public function orWhere(...$arguments): static
    {
        return $this->addCondition('or', ...$arguments);
    }

    public function whereIn(string $field, array $values): static
    {
        return $this->addCondition('and', $field, 'in', $values);
    }

    public function orWhereIn(string $field, array $values): static
    {
        return $this->addCondition('or', $field, 'in', $values);
    }

    public function whereNotIn(string $field, array $values): static
    {
        return $this->addCondition('and', $field, 'not in', $values);
    }

    public function orWhereNotIn(string $field, array $values): static
    {
        return $this->addCondition('or', $field, 'not in', $values);
    }

    protected function addCondition(string $boolean, ...$arguments): static
    {
        if ($arguments === []) {
            throw new InvalidQueryArgumentsException();
        }

        $this->processConditionArguments($boolean, $arguments);

        return $this;
    }

    protected function processConditionArguments(string $boolean, array $arguments): void
    {
        if ($arguments === []) {
            return;
        }

        if (! array_is_list($arguments)) {
            $this->processAssociativeConditionArguments($boolean, $arguments);

            return;
        }

        $first = $arguments[0] ?? null;

        if (is_callable($first)) {
            $first($this);

            return;
        }

        if (is_array($first) && count($arguments) === 1) {
            $this->processConditionArguments($boolean, $first);

            return;
        }

        if (is_array($first)) {
            $this->processListConditionArguments($boolean, $arguments);

            return;
        }

        if (count($arguments) === 1) {
            throw new InvalidQueryArgumentsException();
        }

        $this->conditions[] = $this->formatCondition($boolean, $arguments);
    }

    protected function processAssociativeConditionArguments(string $boolean, array $arguments): void
    {
        if ($this->isConditionArray($arguments)) {
            $this->conditions[] = $this->formatCondition($boolean, $arguments);

            return;
        }

        foreach ($arguments as $field => $value) {
            if (is_int($field)) {
                $this->processConditionArguments($boolean, is_array($value) ? $value : [$value]);

                continue;
            }

            $this->conditions[] = $this->formatCondition($boolean, [$field, '=', $value]);
        }
    }

    protected function processListConditionArguments(string $boolean, array $arguments): void
    {
        if ($this->isConditionArray($arguments)) {
            $this->conditions[] = $this->formatCondition($boolean, $arguments);

            return;
        }

        foreach ($arguments as $argument) {
            $this->processConditionArguments($boolean, is_array($argument) ? $argument : [$argument]);
        }
    }

    protected function formatCondition(string $boolean, array $arguments): array
    {
        $parts = $this->normaliseConditionParts($arguments);

        return [
            'boolean' => $boolean,
            'field' => $parts['field'],
            'operator' => strtolower((string) $parts['operator']),
            'value' => $parts['value'],
        ];
    }

    protected function normaliseConditionParts(array $arguments): array
    {
        if (count($arguments) === 2) {
            [$field, $value] = array_values($arguments);

            return [
                'field' => $field,
                'operator' => '=',
                'value' => $value,
            ];
        }

        if (count($arguments) < 3) {
            throw new InvalidQueryArgumentsException();
        }

        [$field, $operator, $value] = array_values($arguments);

        return [
            'field' => $field,
            'operator' => $operator,
            'value' => $value,
        ];
    }

    public function orderBy(string $field, string $direction = 'asc'): static
    {
        $this->orders[] = [
            'field' => $field,
            'direction' => strtolower($direction) === 'desc' ? 'desc' : 'asc',
        ];

        return $this;
    }

    public function limit(int $limit): static
    {
        $this->limit = max(1, $limit);

        return $this;
    }

    public function offset(int $offset): static
    {
        $this->offset = max(0, $offset);

        return $this;
    }

    public function first(): ?array
    {
        $previousLimit = $this->limit;
        $previousOffset = $this->offset;

        $this->limit(1);

        $result = $this->get()[0] ?? null;

        $this->limit = $previousLimit;
        $this->offset = $previousOffset;

        return $result;
    }

    public function find(string $id, array $options = []): ?array
    {
        $this->ensureResourceIsSet();

        $parameters = [];

        if ($this->includes) {
            $parameters['include'] = implode(',', array_unique($this->includes));
        }

        foreach ($this->buildFieldParameters() as $resource => $fields) {
            $parameters['fields['.$resource.']'] = implode(',', $fields);
        }

        $options = array_merge($this->cacheOptions, $options);

        $result = $this->client->retrieve($this->resource, $id, $parameters, $options);

        $this->lastResponse = $this->prepareResponse($result);

        return $this->lastResponse['data'] ?? null;
    }

    public function get(): array
    {
        $this->ensureResourceIsSet();

        $parameters = $this->buildParameters();
        $options = $this->cacheOptions;

        $response = $this->executeListQuery($parameters, $options);

        $this->lastResponse = $this->prepareResponse($response);

        return $this->lastResponse['data'] ?? [];
    }

    public function getConditions(): array
    {
        return $this->conditions;
    }

    public function getConditionSignature(): array
    {
        return array_map(function (array $condition) {
            return [
                'boolean' => $condition['boolean'],
                'field' => $condition['field'],
                'operator' => $condition['operator'],
                'value' => $condition['value'],
            ];
        }, $this->conditions);
    }

    public function getOrders(): array
    {
        return $this->orders;
    }

    public function getLimit(): ?int
    {
        return $this->limit;
    }

    public function getOffset(): ?int
    {
        return $this->offset;
    }

    public function getLastResponse(): array
    {
        return $this->lastResponse;
    }

    public function getIncluded(): array
    {
        return $this->lastResponse['included'] ?? [];
    }

    public function getMeta(): array
    {
        return $this->lastResponse['meta'] ?? [];
    }

    public function getLinks(): array
    {
        return $this->lastResponse['links'] ?? [];
    }

    protected function prepareResponse(mixed $response): array
    {
        if (! is_array($response)) {
            return [];
        }

        if (! isset($response['included']) || ! is_array($response['included']) || $response['included'] === []) {
            return $response;
        }

        $response['data'] = $this->mergeIncludedIntoData($response['data'] ?? [], $response['included']);

        return $response;
    }

    protected function mergeIncludedIntoData(mixed $data, array $included): mixed
    {
        if (! is_array($data) || $data === []) {
            return $data;
        }

        $index = $this->indexIncludedResources($included);
        $resolved = [];

        if (array_is_list($data)) {
            return array_map(function ($resource) use ($index, &$resolved) {
                return is_array($resource) ? $this->mergeIncludedIntoResource($resource, $index, $resolved) : $resource;
            }, $data);
        }

        return $this->mergeIncludedIntoResource($data, $index, $resolved);
    }

    protected function mergeIncludedIntoResource(array $resource, array $index, array &$resolved): array
    {
        if (! isset($resource['relationships']) || ! is_array($resource['relationships'])) {
            return $resource;
        }

        $attributes = isset($resource['attributes']) && is_array($resource['attributes'])
            ? $resource['attributes']
            : [];

        foreach ($resource['relationships'] as $name => $relationship) {
            if (! is_array($relationship)) {
                continue;
            }

            $related = $relationship['data'] ?? null;

            if ($related === null) {
                $attributes[$name] = null;

                continue;
            }

            if (is_array($related) && array_is_list($related)) {
                $attributes[$name] = array_values(array_filter(array_map(function ($item) use ($index, &$resolved) {
                    return is_array($item) ? $this->resolveIncludedResource($item, $index, $resolved) : null;
                }, $related), static function ($item) {
                    return $item !== null;
                }));

                continue;
            }

            $attributes[$name] = is_array($related)
                ? $this->resolveIncludedResource($related, $index, $resolved)
                : null;
        }

        if ($attributes !== []) {
            $resource['attributes'] = array_merge($resource['attributes'] ?? [], $attributes);
        }

        return $resource;
    }

    protected function resolveIncludedResource(array $identifier, array $index, array &$resolved): ?array
    {
        $type = $identifier['type'] ?? null;
        $id = $identifier['id'] ?? null;

        if (! $type || ! $id) {
            return null;
        }

        if (isset($resolved[$type][$id])) {
            return $resolved[$type][$id];
        }

        if (! isset($index[$type][$id])) {
            return $resolved[$type][$id] = [
                'id' => $id,
                'type' => $type,
            ];
        }

        $resource = $index[$type][$id];

        $flattened = ($resource['attributes'] ?? []);
        $flattened['id'] = $resource['id'] ?? $id;
        $flattened['type'] = $type;

        // Seed the resolved cache with a placeholder to guard against cyclic
        // relationship graphs. This prevents recursive calls from re-entering
        // the same resource before it has been fully resolved.
        $resolved[$type][$id] = [
            'id' => $flattened['id'],
            'type' => $flattened['type'],
        ];

        if (isset($resource['relationships']) && is_array($resource['relationships'])) {
            foreach ($resource['relationships'] as $name => $relationship) {
                if (! is_array($relationship)) {
                    continue;
                }

                $related = $relationship['data'] ?? null;

                if ($related === null) {
                    $flattened[$name] = null;

                    continue;
                }

                if (is_array($related) && array_is_list($related)) {
                    $flattened[$name] = array_values(array_filter(array_map(function ($item) use ($index, &$resolved) {
                        return is_array($item) ? $this->resolveIncludedResource($item, $index, $resolved) : null;
                    }, $related), static function ($item) {
                        return $item !== null;
                    }));

                    continue;
                }

                $flattened[$name] = is_array($related)
                    ? $this->resolveIncludedResource($related, $index, $resolved)
                    : null;
            }
        }

        return $resolved[$type][$id] = $flattened;
    }

    protected function indexIncludedResources(array $included): array
    {
        $index = [];

        foreach ($included as $resource) {
            if (! is_array($resource)) {
                continue;
            }

            $type = $resource['type'] ?? null;
            $id = $resource['id'] ?? null;

            if (! $type || ! $id) {
                continue;
            }

            $index[$type][$id] = $resource;
        }

        return $index;
    }

    protected function buildParameters(): array
    {
        $parameters = [];

        foreach ($this->buildFieldParameters() as $resource => $fields) {
            $parameters['fields['.$resource.']'] = implode(',', $fields);
        }

        if ($this->includes) {
            $parameters['include'] = implode(',', array_unique($this->includes));
        }

        if ($filters = $this->compileFilters()) {
            foreach ($filters as $key => $value) {
                $parameters['filter[q]['.$key.']'] = $value;
            }
        }

        if ($this->orders) {
            $sorts = array_map(function (array $order) {
                return ($order['direction'] === 'desc' ? '-' : '').$order['field'];
            }, $this->orders);

            $parameters['sort'] = implode(',', $sorts);
        }

        if ($this->limit !== null) {
            $parameters['page[size]'] = $this->limit;
        }

        if ($this->offset !== null) {
            $parameters['page[number]'] = (int) floor(($this->offset / max(1, $this->limit ?? 1)) + 1);
        }

        return $parameters;
    }

    protected function executeListQuery(array $parameters, array $options): mixed
    {
        $callback = fn () => $this->client->listResources($this->resource, $parameters, $options);

        if (! $this->cacheHandler) {
            return $callback();
        }

        $cacheKey = $this->resource.'?'.http_build_query($parameters);

        return $this->cacheHandler->rememberQuery($cacheKey, $callback, $options);
    }

    protected function compileFilters(): array
    {
        if ($this->conditions === []) {
            return [];
        }

        $filters = [];

        foreach ($this->conditions as $condition) {
            $suffix = $this->resolveOperatorSuffix($condition['operator'] ?? '=');
            $key = trim($condition['field']);

            if ($key === '') {
                continue;
            }

            $filterKey = $suffix ? $key.'_'.$suffix : $key;
            $filters[$filterKey] = $this->normaliseFilterValue($condition['operator'], $condition['value']);
        }

        return $filters;
    }

    protected function parseInclude(string $include): array
    {
        $fields = [];

        if (str_contains($include, ':')) {
            [$include, $fieldList] = explode(':', $include, 2);
            $include = trim($include);
            $fields = array_filter(array_map('trim', explode(',', (string) $fieldList)));
        }

        return [$include, $fields];
    }

    protected function addFieldFromSelection(mixed $field): bool
    {
        if (is_object($field)) {
            if (! method_exists($field, '__toString')) {
                return false;
            }

            $field = (string) $field;
        }

        if (! is_scalar($field)) {
            return false;
        }

        $field = trim((string) $field);

        if ($field === '') {
            return false;
        }

        $field = str_replace('->', '.', $field);

        if (str_contains($field, '.')) {
            // The field belongs to the last relationship in the path, as with include field lists:
            // line_items.sku.code selects code on sku.
            $segments = array_map('trim', explode('.', $field));
            $relatedField = (string) array_pop($segments);
            $relationship = (string) array_pop($segments);

            if ($relationship === '' || $relatedField === '') {
                return false;
            }

            $this->relationshipFields[$relationship][] = $relatedField;

            return true;
        }

        $this->fields[] = $field;

        return true;
    }

    protected function buildFieldParameters(): array
    {
        // A resource type only gets a fields[...] parameter once fields have been chosen for it,
        // by select() or by the `relationship:field,field` include syntax. Without one,
        // Commerce Layer returns the full record.
        //
        // fields[...] is keyed by resource type, so the selections for every relationship of a
        // type (and for the primary resource, if they share its type) form one list, and that
        // list restricts every record of the type in the response.
        $fieldParameters = [];

        if ($this->fields !== []) {
            $fieldParameters[$this->resource] = $this->fields;
        }

        foreach ($this->relationshipFields as $relationship => $relationshipFieldsForResource) {
            $type = $this->resolveRelationshipType((string) $relationship);

            if ($type === null || $relationshipFieldsForResource === []) {
                continue;
            }

            $fieldParameters[$type] = array_merge($fieldParameters[$type] ?? [], $relationshipFieldsForResource);
        }

        $restrictedTypes = array_keys($fieldParameters);

        // Add each included relationship to its parent's type when that type is restricted, so
        // the linkage still comes back. The parent's type decides this, not the relationship it
        // was selected through: with default_shipping_method:name, shipments.shipping_method
        // records are restricted too and still need their shipping_zone linkage. A polymorphic
        // parent's type is unknown, so nothing is added under it.
        foreach ($this->includes as $include) {
            $segments = array_values(array_filter(array_map('trim', explode('.', $include))));
            $parentType = $this->resource;

            foreach ($segments as $segment) {
                if ($parentType !== null && in_array($parentType, $restrictedTypes, true)) {
                    $fieldParameters[$parentType][] = $segment;
                }

                $parentType = $this->resolveRelationshipType($segment);
            }
        }

        // Keep the primary records identifiable whenever their type is restricted.
        if (
            isset($fieldParameters[$this->resource])
            && ! in_array($this->identifier, $fieldParameters[$this->resource], true)
        ) {
            array_unshift($fieldParameters[$this->resource], $this->identifier);
        }

        foreach ($fieldParameters as $resource => $resourceFields) {
            $resourceFields = array_values(array_filter(array_unique(array_map('trim', $resourceFields))));

            if ($resourceFields === []) {
                unset($fieldParameters[$resource]);
                continue;
            }

            $fieldParameters[$resource] = $resourceFields;
        }

        return $fieldParameters;
    }

    /**
     * The resource type for a relationship: its type from the app's map or else the defaults,
     * null when it is polymorphic, or its own name when neither maps it.
     */
    protected function resolveRelationshipType(string $relationship): ?string
    {
        if (array_key_exists($relationship, $this->relationshipTypes)) {
            $type = $this->relationshipTypes[$relationship];
        } elseif (array_key_exists($relationship, $defaults = $this->defaultRelationshipTypes())) {
            $type = $defaults[$relationship];
        } else {
            return $relationship;
        }

        return is_string($type) && trim($type) !== '' ? trim($type) : null;
    }

    protected function resolveOperatorSuffix(string $operator): string
    {
        return match (strtolower($operator)) {
            '=', 'eq' => 'eq',
            '!=' => 'not_eq',
            '>' => 'gt',
            '>=', 'gte' => 'gteq',
            '<' => 'lt',
            '<=', 'lte' => 'lteq',
            'like', 'cont' => 'cont',
            'not like' => 'not_cont',
            'in' => 'in',
            'not in' => 'not_in',
            default => trim(str_replace(' ', '_', strtolower($operator))),
        };
    }

    protected function normaliseFilterValue(string $operator, mixed $value): string
    {
        $operator = strtolower($operator);

        if (in_array($operator, ['in', 'not in'], true)) {
            $value = is_array($value) ? $value : [$value];

            return implode(',', array_map('strval', $value));
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return implode(',', array_map('strval', $value));
        }

        return (string) $value;
    }

    protected function isConditionArray(mixed $value): bool
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return false;
        }

        return count($value) >= 2 && is_string($value[0]);
    }

    protected function ensureResourceIsSet(): void
    {
        if (! $this->resource) {
            throw new ObjectNotSpecifiedException('A resource must be specified before executing a query.');
        }
    }
}
