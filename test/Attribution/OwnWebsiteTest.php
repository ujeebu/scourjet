<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\OwnWebsite;
use PHPUnit\Framework\TestCase;

/**
 * A website column holds the entity's own site: never a profile page on a directory or a booking
 * platform, a social profile, a maps or messaging link, or a placeholder. Hosts are made up,
 * modelled on the values the audit judged on run 3.
 */
final class OwnWebsiteTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
    ];

    public function test_a_home_page_is_the_entitys_own_site(): void
    {
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.lagoon-studio.example/', 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('http://www.group-practice.example', 'Ann Lee'), 'a group site the entity gives is its site');
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.ann-lee.example/fr/', 'Ann Lee'), 'a language segment is the home page');
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://business.example/?m=true&utm_source=maps', 'Ann Lee'), 'a query is no page');
    }

    public function test_a_page_on_a_host_named_after_the_entity_is_its_own(): void
    {
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.acme-tools.example/products/hammer', 'Acme Tools Hammer'));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://drannlee.example/contact', 'Dr. Ann Lee'));
    }

    public function test_a_profile_page_needs_positive_evidence_or_a_slug_that_does_not_name_the_entity(): void
    {
        // A deep page naming the entity on an unknown host: kept without evidence of a platform.
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://bookings.example/rendez-vous/docteurs/lee-ann-1222', 'Dr Ann LEE'));
        // The same page on a host known to list entries (a listing of the search, a learned directory, a host carrying many entries' pages).
        $this->assertSame(OwnWebsite::PROFILE, OwnWebsite::verdict('https://bookings.example/rendez-vous/docteurs/lee-ann-1222', 'Dr Ann LEE', ['bookings.example']));
        $this->assertSame(OwnWebsite::PROFILE, OwnWebsite::verdict('http://www.finder.example/ma/surgery/rabat/ann-lee-1', 'Ann Lee', ['finder.example']));
        // Without a name in the slug: a page two segments deep, or a record number of 4 digits or more.
        $this->assertSame(OwnWebsite::PROFILE, OwnWebsite::verdict('https://finder.example/public/cabinet/cmiixbepf0088c863bgflz5w6', 'Cabinet Ann Lee'));
        $this->assertSame(OwnWebsite::PROFILE, OwnWebsite::verdict('https://bookings.example/doc-12345', 'Ann Lee'));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://bookings.example/lee-ann-12345', 'Ann Lee'), 'a name word in the slug');
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://monsite.example/page-3', 'Cabinet Y'), 'a short number is no record id');
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.clinic2go.example/clinique-2', 'Clinique A'));
    }

    public function test_a_page_of_a_practice_or_brand_site_stays(): void
    {
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.cliniquex.example/equipe/dr-smith', 'Dr Smith'));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.lg.com/ma_fr/televiseurs/oled/oled65c3', 'LG OLED65C3'), 'a short brand host named after the entity');
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.group.example/team/cardiology/ann', 'Ann Lee', [], ['group.example']), 'a host seen as a home page in the dataset');
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.group.example/team/cardiology/ann', 'Ann Lee', ['group.example'], ['group.example']), 'a practice site listing its people');
    }

    public function test_an_opaque_search_redirect_is_resolved_first_and_kept_when_it_cannot_be(): void
    {
        $goto = 'https://www.google.com/goto?url=CAEScQHuR6pNjjrfVX9JgF7SSTY2';
        $this->assertSame(OwnWebsite::REDIRECT_UNRESOLVED, OwnWebsite::verdict($goto, 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict($goto, 'Lagoon Studio', resolve: static fn(string $u): ?string => 'https://www.lagoon-studio.example/'));
        $this->assertSame(OwnWebsite::SOCIAL, OwnWebsite::verdict($goto, 'Lagoon Studio', resolve: static fn(string $u): ?string => 'https://instagram.com/lagoon'));
        [$kept, $notOwn] = OwnWebsite::apply(['name' => 'Lagoon Studio', 'website' => $goto], self::SCHEMA);
        $this->assertSame($goto, $kept['website'], 'kept, noted');
        $this->assertSame(OwnWebsite::REDIRECT_UNRESOLVED, $notOwn['website']['reason']);
        $this->assertTrue($notOwn['website']['kept']);
    }

    public function test_a_hosts_carrying_many_entries_pages_is_a_platform_and_a_home_page_host_is_a_site(): void
    {
        $row = static fn(string $id, string $name, string $site): \App\Lib\Harvester\Domain\DatasetRow => new \App\Lib\Harvester\Domain\DatasetRow($id, 'ds', 1, ['name' => $name, 'website' => $site], [], [], 50, 'pending', null, $id);
        $hosts = \App\Lib\Harvester\Attribution\WebsiteHosts::of([
            $row('a', 'Ann Lee', 'https://bookings.example/p/ann-lee'), $row('b', 'Bob Ray', 'https://www.bookings.example/p/bob-ray'),
            $row('c', 'Cy Moss', 'https://bookings.example/p/cy-moss'), $row('d', 'Dee Sun', 'https://dee-sun.example/'),
            $row('e', 'Eve Hall', 'https://twice.example/p/eve'), $row('f', 'Eve Hall', 'https://twice.example/p/eve-hall'),
        ], self::SCHEMA, ['dir.example']);
        $this->assertSame(['bookings.example', 'dir.example'], $hosts->directories([]));
        $this->assertSame(['dee-sun.example'], $hosts->homes());
        $hosts->note(['name' => 'Fay Kim', 'website' => 'https://twice.example/p/fay']);
        $this->assertNotContains('twice.example', $hosts->directories([]), 'one entry written twice and one more: two entries');
        $hosts->note(['name' => 'Gus Orr', 'website' => 'https://twice.example/p/gus']);
        $this->assertContains('twice.example', $hosts->directories([]), 'three distinct entries now');
    }

    public function test_a_product_page_one_level_down_on_its_makers_site_stays(): void
    {
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.makerco.example/marketplace-data-extraction', 'Marketplace Data Extraction'));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.makerco.example/marketplace-data-extraction', 'Marketplace Data Extraction', readHosts: ['makerco.example']), 'read from that very page');
        $this->assertSame(OwnWebsite::PROFILE, OwnWebsite::verdict('https://www.finder.example/listing/arts-studio/', "Art's Studio", readHosts: ['finder.example']), 'a deep page of the site it was read from');
    }

    public function test_any_page_of_a_directory_host_is_no_website_unless_named_after_the_entity(): void
    {
        $this->assertSame(OwnWebsite::PROFILE, OwnWebsite::verdict('https://www.finder.example/ann', 'Ann Lee', ['finder.example']));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://finder.example', 'Ann Lee', ['www.finder.example']), 'a home page: a practice site listing its people');
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://annlee.example', 'Ann Lee', ['annlee.example']), 'a host named after the entity is its own, a listing or not');
    }

    public function test_social_maps_messaging_and_placeholder_links_are_no_website(): void
    {
        $this->assertSame(OwnWebsite::SOCIAL, OwnWebsite::verdict('https://instagram.com/lagoon_studio?igshid=YmMy', 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::SOCIAL, OwnWebsite::verdict('https://www.facebook.com/lagoonstudio', 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::SOCIAL, OwnWebsite::verdict('https://linktr.ee/LagoonStudio', 'Lagoon Studio'), 'a link-in-bio page');
        $this->assertSame(OwnWebsite::LINK, OwnWebsite::verdict('https://wa.me/message/YJUSBEK3', 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::LINK, OwnWebsite::verdict('https://maps.google.com/?cid=123', 'Lagoon Studio'));
                $this->assertSame(OwnWebsite::LINK, OwnWebsite::verdict('https://share.google/2j06zVSxsWX', 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::LINK, OwnWebsite::verdict('https://g.co/kgs/abc', 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::PLACEHOLDER, OwnWebsite::verdict('https://example.com/lagoon-studio', 'Lagoon Studio'));
    }

    public function test_a_free_site_builders_page_is_the_entitys_own_site(): void
    {
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://sites.google.com/view/www-lagoon-com/accueil?authuser=0', 'Lagoon Studio'));
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://lagoon.wixsite.com/studio', 'Lagoon Studio'));
    }

    public function test_a_redirect_link_is_judged_by_its_target(): void
    {
        $this->assertSame(OwnWebsite::OWN, OwnWebsite::verdict('https://www.google.com/url?q=https://www.lagoon-studio.example/', 'Lagoon Studio'));
    }

    public function test_apply_drops_what_is_not_the_own_site_and_leaves_other_fields(): void
    {
        $fields = ['name' => 'Dr Ann LEE', 'phone' => '+15125550142', 'website' => 'https://bookings.example/rendez-vous/docteurs/lee-ann-1222'];
        [$kept, $notOwn] = OwnWebsite::apply($fields, self::SCHEMA, ['bookings.example']);
        $this->assertSame(['name' => 'Dr Ann LEE', 'phone' => '+15125550142'], $kept);
        $this->assertSame(['website' => ['value' => 'https://bookings.example/rendez-vous/docteurs/lee-ann-1222', 'reason' => OwnWebsite::PROFILE]], $notOwn);

        [$kept] = OwnWebsite::apply(['name' => 'Ann Lee', 'website' => 'https://www.annlee.example'], self::SCHEMA);
        $this->assertSame('https://www.annlee.example', $kept['website']);
    }

    public function test_a_social_link_goes_to_a_social_column_when_the_schema_has_one(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'social_profile', 'type' => 'url', 'role' => 'meta']];
        [$kept, $notOwn] = OwnWebsite::apply(['name' => 'Lagoon Studio', 'website' => 'https://instagram.com/lagoon_studio'], $schema);
        $this->assertSame(['name' => 'Lagoon Studio', 'social_profile' => 'https://instagram.com/lagoon_studio'], $kept);
        $this->assertSame('social_profile', $notOwn['website']['moved_to']);

        // A column named for another network takes none of it; a filled column is never overwritten.
        $schema = [...self::SCHEMA, ['name' => 'facebook', 'type' => 'url', 'role' => 'meta']];
        [$kept] = OwnWebsite::apply(['name' => 'Lagoon Studio', 'website' => 'https://instagram.com/lagoon_studio'], $schema);
        $this->assertSame(['name' => 'Lagoon Studio'], $kept);
        $schema = [...self::SCHEMA, ['name' => 'instagram', 'type' => 'url', 'role' => 'meta']];
        [$kept] = OwnWebsite::apply(['name' => 'Lagoon Studio', 'website' => 'https://instagram.com/lagoon_studio', 'instagram' => 'https://instagram.com/lagoon'], $schema);
        $this->assertSame(['name' => 'Lagoon Studio', 'instagram' => 'https://instagram.com/lagoon'], $kept);
    }

    public function test_a_url_field_that_is_not_the_entitys_site_is_never_judged(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'source_url', 'type' => 'url', 'role' => 'meta']];
        [$kept, $notOwn] = OwnWebsite::apply(['name' => 'Ann Lee', 'source_url' => 'https://bookings.example/p/lee-ann-2696'], $schema);
        $this->assertSame('https://bookings.example/p/lee-ann-2696', $kept['source_url']);
        $this->assertSame([], $notOwn);
    }
}
