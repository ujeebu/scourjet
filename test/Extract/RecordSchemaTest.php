<?php
namespace App\Test\Extract;

use App\Lib\Harvester\Extract\{LlmExtractor, RecordSchema};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\SingleRecordExtractor;
use PHPUnit\Framework\TestCase;

/**
 * A one-record read whose columns have names the model provider refuses as top-level keys (battery run 1: "Free plan",
 * "Cheapest paid plan (per month)", "Fecha límite"; every detail and gap-fill read of 9 searches failed with "Property keys
 * should match pattern ^[a-zA-Z0-9_.-]{1,64}$") asks them under one object and reads them back; plain names are asked as
 * they always were.
 */
final class RecordSchemaTest extends TestCase
{
    /** The run's columns (search 9db4b3118c00b3a0) and the start of the detail page its reads failed on (saasradar.fr/en/shopify). */
    private const FIELDS = ['Company', 'Website', 'Country', 'Free plan', 'Cheapest paid plan (per month)'];
    private const PAGE = "The go-to choice for launching and growing an online store.\n\nWith no free plan, the real cost often exceeds the base subscription.\n\nBasic\n\n\$39 per month (\$29 billed yearly)\n\nTry Shopify";

    /** @param array<string, mixed> $schema */
    private static function topKeysValid(array $schema): bool
    {
        foreach (array_keys((array) ($schema['properties'] ?? [])) as $k) {
            if (preg_match(RecordSchema::KEY, (string) $k) !== 1) { return false; }
        }
        return true;
    }

    public function test_a_record_of_column_names_with_spaces_and_brackets_is_asked_with_valid_top_level_keys_and_read_back(): void
    {
        $llm = (new FakeLlm())->pushExtract(['record' => ['Company' => 'Shopify', 'Free plan' => 'No', 'Cheapest paid plan (per month)' => '$39 per month']]);
        $out = (new LlmExtractor($llm, 'm'))->record(self::PAGE, self::FIELDS, 'https://www.saasradar.fr/en/shopify');

        $schema = $llm->calls[0]['schema'];
        $this->assertTrue(self::topKeysValid($schema), 'every top-level key is one the provider takes');
        $this->assertSame(self::FIELDS, array_keys($schema['properties']['record']['properties']), 'the columns are asked by their own names, nested');
        $this->assertSame(['Company' => 'Shopify', 'Free plan' => 'No', 'Cheapest paid plan (per month)' => '$39 per month'], $out);
        $this->assertStringContainsString('Return them as one object in "record".', $llm->lastSystemMessage());
    }

    public function test_an_answer_that_gives_the_fields_at_its_top_level_anyway_is_read_as_it_is(): void
    {
        $llm = (new FakeLlm())->pushExtract(['Company' => 'Shopify', 'Free plan' => 'No']);
        $out = (new LlmExtractor($llm, 'm'))->record(self::PAGE, self::FIELDS);
        $this->assertSame(['Company' => 'Shopify', 'Free plan' => 'No'], $out);
    }

    /**
     * Battery run 3: 212 of its 364 record reads were answered with the record wrapped twice ({"record":{"record":{...}}}),
     * every value of them lost (remote-go-jobs-eu: 90 of 92, its Remote policy and Requirements read on 20 job pages, kept on none).
     */
    public function test_an_answer_that_wraps_the_record_twice_is_read_from_the_inner_object(): void
    {
        $llm = (new FakeLlm())->pushExtract(['record' => ['record' => ['Company' => 'Shopify', 'Free plan' => 'No', 'Cheapest paid plan (per month)' => '$39 per month']]]);
        $out = (new LlmExtractor($llm, 'm'))->record(self::PAGE, self::FIELDS);
        $this->assertSame(['Company' => 'Shopify', 'Free plan' => 'No', 'Cheapest paid plan (per month)' => '$39 per month'], $out);

        $shape = RecordSchema::of(['Free plan' => ['type' => 'string']]);
        $this->assertSame(['Free plan' => 'Yes'], $shape->record(['record' => ['record' => ['Free plan' => 'Yes']]]));
        // A column that is itself named "record" keeps its value: only an object holding nothing but another record is unwrapped.
        $this->assertSame(['record' => 'A1', 'Free plan' => 'Yes'], $shape->record(['record' => ['record' => 'A1', 'Free plan' => 'Yes']]));
        $plain = RecordSchema::of(['name' => ['type' => 'string']]);
        $this->assertSame(['record' => ['record' => ['name' => 'x']]], $plain->record(['record' => ['record' => ['name' => 'x']]]), 'a record of plain names is read as it is');
    }

    public function test_accented_names_are_no_plain_keys_either(): void
    {
        $shape = RecordSchema::of(['Licitación' => ['type' => 'string'], 'Fecha límite' => ['type' => 'string']]);
        $this->assertTrue($shape->wrapped());
        $this->assertTrue(self::topKeysValid($shape->schema));
    }

    public function test_a_record_of_plain_names_is_asked_exactly_as_before(): void
    {
        $llm = (new FakeLlm())->pushExtract(['name' => 'Quill', 'phone' => '+1 555 0100']);
        $out = (new LlmExtractor($llm, 'm'))->record('Quill +1 555 0100', ['name', 'phone']);

        $this->assertSame(['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'phone' => ['type' => 'string']]], $llm->calls[0]['schema']);
        $this->assertStringStartsWith('Extract the single record described by this web page as JSON with exactly these fields: name, phone. Use an empty string',
            $llm->lastSystemMessage(), 'the prompt is the one its recordings answer');
        $this->assertSame(['name' => 'Quill', 'phone' => '+1 555 0100'], $out);
    }

    public function test_the_single_record_reader_asks_and_reads_such_names_the_same_way(): void
    {
        $llm = (new FakeLlm())->pushExtract(['record' => ['Organismo' => 'Ayuntamiento de Sevilla', 'Fecha límite' => '15/01/2027']]);
        $scrape = new class implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public function fetch(string $url, array $opts = []): string { return ''; }
        };
        $x = new SingleRecordExtractor($scrape, $llm, 'm', ['Organismo', 'Fecha límite']);
        $ref = new \ReflectionMethod($x, 'llmExtract');
        $out = $ref->invoke($x, '<html><body><h1>Limpieza de edificios municipales</h1><p>Organismo: Ayuntamiento de Sevilla. Fecha límite: 15/01/2027</p></body></html>');

        $this->assertTrue(self::topKeysValid($llm->calls[0]['schema']));
        $this->assertSame(['Organismo' => 'Ayuntamiento de Sevilla', 'Fecha límite' => '15/01/2027'], $out);
    }
}
