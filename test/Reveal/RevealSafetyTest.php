<?php
namespace Test\Reveal;

use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Reveal\{PremiumRelay, Redaction, RevealControls, RevealRecipe, RevealResult, RevealScript, RevealVocabulary};
use PHPUnit\Framework\TestCase;

/** The review's safety fixes on the PHP side: recipe validation, labels, deny words, globs, folding, relay flags. */
final class RevealSafetyTest extends TestCase
{
    public function test_a_recipe_control_needs_a_text_pattern_or_a_selector_with_an_id_or_attribute(): void
    {
        $v = RevealVocabulary::installed();
        foreach ([['role' => 'button'], ['selector' => 'a.viewphone'], ['selector' => 'div.card > button.tel', 'role' => 'button']] as $bare) {
            $this->assertNull(RevealRecipe::tryFrom(['click' => [$bare]], $v), json_encode($bare));
        }
        foreach ([['text_pattern' => 'view phone'], ['selector' => 'a.viewphone', 'text_pattern' => 'view phone'], ['selector' => 'button#show-tel'],
            ['selector' => 'span[data-phone-reveal]', 'role' => 'button']] as $ok) {
            $this->assertNotNull(RevealRecipe::tryFrom(['click' => [$ok]], $v), json_encode($ok));
        }
    }

    public function test_a_capture_glob_collapses_its_stars_and_holds_few(): void
    {
        $v = RevealVocabulary::installed();
        $this->assertSame('/api/*/contact/*', RevealRecipe::fromArray(['capture_glob' => '/api/**/contact/***'], $v)->captureGlob);
        $this->assertNull(RevealRecipe::tryFrom(['capture_glob' => '/*/*/*/*'], $v));
    }

    public function test_learned_controls_carry_the_phrase_they_matched(): void
    {
        $r = new RevealResult('', [
            ['label' => 'View Phone', 'path' => 'a.btn.viewphone', 'phrase' => 'view phone', 'decision' => 'clicked', 'changed' => true],
            ['label' => '', 'path' => 'span.icon', 'decision' => 'clicked', 'changed' => true],
            ['label' => '', 'path' => 'span[data-phone]', 'decision' => 'clicked', 'changed' => true],
        ], [], 0, 0.0, false, null, true, 'custom_js');

        $this->assertSame([['selector' => 'a.btn.viewphone', 'text_pattern' => 'view phone'], ['selector' => 'span[data-phone]']], $r->clickedControls(),
            'a control matched by neither a phrase nor an attribute selector is not learned');
    }

    public function test_a_learned_recipe_is_used_only_on_its_own_layout(): void
    {
        $k = new HostKnowledge(null);
        $k->noteRevealWorked('x.test', '/doctor/a/*', ['click' => [['text_pattern' => 'view phone']], 'source' => 'learned'], ['phone'], 1, 1);

        $this->assertNotNull($k->reveal('x.test', '/doctor/a/*', 86400));
        $this->assertNull($k->reveal('x.test', '/doctor/b/*', 86400));
        $this->assertNull($k->reveal('x.test', '/x', 86400));
        $this->assertSame(['x.test'], $k->revealHosts(86400), 'the host still has a reveal somewhere');
    }

    public function test_the_static_check_judges_every_label_part_whole(): void
    {
        $c = new RevealControls(RevealVocabulary::installed());
        $html = '<body><button data-action="subscribe" data-phone="1"></button>'
            . '<button>View phone <span>' . str_repeat('more words here ', 12) . '</span> buy now</button>'
            . '<button title="Unlock it" aria-label="View phone">☎</button>'
            . '<button data-number="1">Go</button><button data-show="1">Go</button></body>';
        $this->assertSame([], $c->find($html));
        $this->assertCount(1, $c->find('<body><button data-whatsapp="1">☎</button></body>'));
    }

    public function test_the_deny_list_covers_every_supported_language_and_state_changers(): void
    {
        $v = RevealVocabulary::installed();
        foreach (['Inloggen', 'Registreren', 'Kopen', 'Bestellen', 'Betalen', 'Verwijderen', 'Accepteren', 'Weigeren', 'Versturen', 'Boeken',
            'Jetzt bestellen', 'Einloggen', 'Zahlen', 'Zustimmen', 'Ordina ora', 'Mi pedido', 'Suscripción', 'Enviar', 'Comprar',
            'Unlock number', 'Débloquer le numéro', 'Desbloquear', 'Nummer freischalten', 'Sblocca il numero',
            'Vote', 'Was this helpful?', 'Add to favourites', 'Save', 'Claim this listing', 'Rate', 'Write a review', 'Message',
            'Voter', 'Ajouter aux favoris', 'Enregistrer', 'Laisser un avis', 'Envoyer un message', 'Guardar', 'Valorar', 'Speichern', 'Bewerten',
            'Salva', 'Recensione', 'Salvar', 'Avaliar', 'Opslaan', 'Beoordelen', 'Bericht'] as $label) {
            $this->assertNotNull($v->denied($label), $label);
        }
        foreach ($v->kinds as $kind => $phrases) {
            foreach ($phrases as $p) {
                $this->assertNull($v->denied($p), "$kind phrase '$p' is denied");
            }
        }
        $this->assertNotContains('number', $v->dataAttributes);
        $this->assertNotContains('show', $v->dataAttributes);
    }

    public function test_folding_without_intl_gives_what_it_gives_with_it(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('intl is needed to compare with');
        }
        $v = RevealVocabulary::installed();
        $samples = ['Afficher le TÉLÉPHONE', 'Numéro surtaxé', 'Ver teléfono', 'Mostra di più', 'Löschen', 'Ação', 'إظهار الرقم', 'أرسل', 'Ŝanĝi ĉiujn', 'Tiếng Việt'];
        foreach (array_merge($samples, $v->deny, $v->surcharge, $v->barriers, ...array_values($v->kinds)) as $t) {
            $this->assertSame(RevealVocabulary::fold($t, true), RevealVocabulary::fold($t, false), $t);
        }
        // The raw lists, before folding: their accented spellings too.
        $raw = self::rawDeny();
        foreach ($raw as $t) {
            $this->assertSame(RevealVocabulary::fold($t, true), RevealVocabulary::fold($t, false), $t);
        }
    }

    public function test_folding_in_a_php_without_intl_gives_what_it_gives_with_it(): void
    {
        $root = dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . 'if (extension_loaded("intl")) { echo "intl"; exit; }'
            . '$v = App\\Lib\\Harvester\\Reveal\\RevealVocabulary::installed();'
            . '$raw = []; foreach (json_decode(file_get_contents(' . var_export($root . '/app/Config/reveal_deny.json', true) . '), true)["categories"] as $c) { foreach ($c as $ws) { array_push($raw, ...$ws); } }'
            . '$raw[] = "Afficher le TÉLÉPHONE"; $raw[] = "إظهار الرقم"; $raw[] = "Tiếng Việt";'
            . 'echo json_encode(["folded" => array_map(fn($t) => App\\Lib\\Harvester\\Reveal\\RevealVocabulary::fold($t), $raw), "raw" => $raw, "deny" => $v->deny]);';
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -n -d extension=mbstring -r ' . escapeshellarg($code) . ' 2>/dev/null');
        $got = is_string($out) ? json_decode($out, true) : null;
        if (!is_array($got)) {
            $this->markTestSkipped('no PHP without intl to run (' . trim((string) $out) . ')');
        }
        foreach ($got['raw'] as $i => $t) {
            $this->assertSame(RevealVocabulary::fold($t, true), $got['folded'][$i], $t);
        }
        $this->assertSame(RevealVocabulary::installed()->deny, $got['deny'], 'the folded deny list is the same without intl (the Normalizer polyfill, else the table)');
    }

    public function test_surcharge_wording_flags_only_the_number_it_was_found_with(): void
    {
        $p = PremiumRelay::installed();
        $types = ['phone' => 'phone', 'mobile' => 'phone'];
        $values = ['phone' => '01 00 00 00 01', 'mobile' => '06 00 00 00 02'];
        $this->assertSame(['phone'], $p->flagged($values, $types, ['Appelez le 01 00 00 00 01 - service 0,80 €/min'], ['FR']));
        $this->assertSame([], $p->flagged($values, $types, [], ['FR']));
        $this->assertSame(['phone'], $p->flagged(['phone' => '0899 00 00 01'], $types, [], ['FR']), 'a premium range needs no wording');
    }

    public function test_captured_responses_are_redacted_again_when_read_back(): void
    {
        $html = '<script type="application/json" id="sj-reveal-a1b2c3d4" data-state="done">'
            . '{"state":"done","log":[],"captured":[{"url":"https://x.test/api/c?sig=1#f","json":{"phone":"1","auth":{"x":1},"apiKey":"k"}},'
            . '{"url":"https://x.test/api/d","text":"{\"session\":\"abc\",\"phone\":\"2\""}],"flags":{},"clicks":0}</script>';
        $r = RevealScript::results($html, 'a1b2c3d4');

        $this->assertSame('https://x.test/api/c', $r['captured'][0]['url']);
        $this->assertSame(['phone' => '1', 'auth' => Redaction::MASK, 'apiKey' => Redaction::MASK], $r['captured'][0]['json']);
        $this->assertSame('{"session":"[redacted]","phone":"2"', $r['captured'][1]['text']);
        $this->assertNull(RevealScript::results($html, 'ffffffff'), 'another run\'s marker is not read');
    }

    /** @return list<string> every deny word as written in the list */
    private static function rawDeny(): array
    {
        $raw = [];
        foreach (json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/reveal_deny.json'), true)['categories'] as $c) {
            foreach ($c as $words) {
                array_push($raw, ...$words);
            }
        }
        return $raw;
    }

    /** The languages every deny category covers. */
    private const LANGUAGES = ['en', 'fr', 'es', 'de', 'it', 'pt', 'nl', 'ar'];

    public function test_every_deny_category_covers_every_supported_language(): void
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/reveal_deny.json'), true);
        $this->assertIsArray($d['categories'] ?? null);
        foreach (['subscribe', 'login', 'signup', 'consent', 'buy', 'confirm', 'delete', 'social', 'unlock', 'call'] as $c) {
            $this->assertArrayHasKey($c, $d['categories']);
        }
        foreach ($d['categories'] as $c => $byLanguage) {
            foreach (self::LANGUAGES as $l) {
                $this->assertNotEmpty($byLanguage[$l] ?? [], "deny category $c has no $l words");
            }
        }
    }

    public function test_the_reviewers_missed_labels_are_denied(): void
    {
        $v = RevealVocabulary::installed();
        foreach (['اشترك', 'سجل', 'إنشاء حساب', 'دخول', 'Sign out', 'Allow all', 'Join now', 'Confirm', 'OK', 'Yes', 'Abmelden', 'Uitloggen', 'Cerrar sesión',
            'Esci', 'Sair', 'Abbestellen', 'Uitschrijven', 'Darse de baja', 'Disiscriviti', 'Résilier', 'Kündigen', 'Opzeggen', 'Alles toestaan', 'Alle zulassen',
            'Permitir todas', 'Consenti', 'Akkoord', 'Ich stimme zu', 'Rejeitar tudo', 'Crear cuenta', 'Crea account', 'Criar conta',
            'Appeler', 'Bellen', 'Oui', 'Confirmer', 'Bevestigen', 'Call now'] as $label) {
            $this->assertNotNull($v->denied($label), $label);
        }
    }

    public function test_a_text_pattern_of_a_generic_word_is_refused(): void
    {
        $v = RevealVocabulary::installed();
        foreach (['ok', 'Yes', 'confirm', 'join', 'add', 'post', 'show', 'more', 'go', 'subscribe', 'Inloggen'] as $word) {
            $this->assertNull(RevealRecipe::tryFrom(['click' => [['text_pattern' => $word]]], $v), $word);
        }
        $this->assertNotNull(RevealRecipe::tryFrom(['click' => [['text_pattern' => 'show phone']]], $v));
    }

    public function test_the_static_check_reads_aria_labelledby_text_for_denied_words(): void
    {
        $c = new RevealControls(RevealVocabulary::installed());
        $this->assertSame([], $c->find('<body><span id="l1">Subscribe to see</span><button aria-labelledby="l1" data-phone="1">View phone</button></body>'));
    }

    public function test_the_static_check_leaves_consent_banners_and_dialogs_alone(): void
    {
        $controls = new RevealControls(RevealVocabulary::installed());
        $page = (string) file_get_contents(dirname(__DIR__) . '/fixtures/reveal/consent_banner.html');
        $this->assertSame(['Afficher le téléphone'], array_column($controls->find($page), 'label'), 'the banner\'s details toggle and the consent dialog\'s button are no controls');

        // A dialog or fixed box without a consent word is no consent banner: its controls count.
        $modal = '<div role="dialog"><p>Example Firm</p><button type="button">Afficher le téléphone</button></div>'
            . '<div style="position: fixed; bottom: 0"><button type="button">Voir plus</button></div>';
        $this->assertSame(['Afficher le téléphone', 'Voir plus'], array_column($controls->find($modal), 'label'));
        $this->assertSame(['cookie', 'consent'], array_slice(RevealVocabulary::installed()->consentContainers, 0, 2));
        $this->assertContains('cookies', RevealVocabulary::installed()->consent);
    }
}

