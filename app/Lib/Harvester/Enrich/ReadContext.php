<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Attribution\WebsiteHosts;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\MergePolicy;
use App\Lib\Harvester\Entity\{Normalizer, SchemaFields};
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Validators\RequestRanges;

/** What one round of targeted reads reads against: the schema as it stands, the search, the merge rules. */
final class ReadContext
{
    /**
     * @param array<string,string> $types field name => type
     * @param list<string> $websiteFields the website-like url fields
     * @param list<Field> $fields the schema as the page reader takes it
     */
    public function __construct(
        public readonly array $schema,
        public readonly Normalizer $normalizer,
        public readonly string $key,
        public readonly array $types,
        public readonly array $websiteFields,
        public readonly string $identityField,
        public readonly array $fields,
        public readonly MergePolicy $policy,
        /** @var list<string> hosts known to list entries, by the stored websites (Attribution\WebsiteHosts) */
        public readonly array $websiteDirectories = [],
        /** @var list<string> hosts seen as an entry's home page */
        public readonly array $websiteHomes = [],
        /** @var array<string, array<string,mixed>> field name => its declarative rules (Validators\RuleValidator) */
        public readonly array $rules = [],
        /** the search's request (a value that only restates its scope is no fact: Read\DerivedValues) */
        public readonly string $objective = '',
        /** @var list<string> the columns under a range the request names (in words or as a constraint): their values decide whether a row is one */
        public readonly array $rangeFields = [],
        /** @var list<string> those of them that hold a year (RequestRanges::yearFields): a date the entity's own node carries gives its year */
        public readonly array $yearFields = [],
    ) {}

    public static function of(FillStore $store, ?\App\Lib\Harvester\Validators\RuleBreaker $breaker = null): self
    {
        $schema = $store->schema();
        $normalizer = $store->normalizer();
        [$directories, $homes] = self::websiteHosts($store, $schema);
        return new self($schema, $normalizer, $store->attemptKey(), SchemaFields::types($schema),
            Normalizer::websiteFieldNames($schema), Normalizer::identityFieldName($schema) ?? '',
            SchemaFields::fields($schema), new MergePolicy($schema, $normalizer), $directories, $homes,
            // A rule the pass's breaker switched off checks no value here either.
            array_filter(self::rules($schema, RequestRanges::of($store->objective(), $schema)), static fn(string $f): bool => $breaker === null || !$breaker->isOff($f), ARRAY_FILTER_USE_KEY),
            $store->objective(),
            array_values(array_map('strval', array_keys($ranges = RequestRanges::of($store->objective(), $schema, $store->constraints())))),
            RequestRanges::yearFields($ranges, $schema));
    }

    /**
     * @param array<string, array<string,mixed>> $ranges the rules that come from the request (they filter rows, never values)
     * @return array<string, array<string,mixed>> field name => the declarative rules it is checked with, for the fields that have any
     */
    private static function rules(array $schema, array $ranges): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name] = Normalizer::describe($f);
            $rules = RequestRanges::checks($f instanceof Field ? $f->rules : Field::valueRules($name, (array) (((array) $f)['rules'] ?? [])), $ranges[$name] ?? []);
            if ($name !== '' && $rules !== []) { $out[$name] = $rules; }
        }
        return $out;
    }

    /** @return array{0: list<string>, 1: list<string>} the stored websites' directories and home hosts */
    private static function websiteHosts(FillStore $store, array $schema): array
    {
        $h = WebsiteHosts::of($store->allRows(), $schema);
        return [$h->directories([]), $h->homes()];
    }
}
