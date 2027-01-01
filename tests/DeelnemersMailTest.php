<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../includes/deelnemers_mail.inc.php';
require_once __DIR__ . '/../includes/mail_tracking.php';
require_once __DIR__ . '/../includes/csrf.php';

final class DeelnemersMailTest extends TestCase
{
    public function testHalfjarenGebruikenHuidigJaarEnExclusieveEinddatum(): void
    {
        $halfjaren = mailHalfjaren(new DateTimeImmutable('2027-01-01'));
        self::assertSame(['plaatsing_2027_1', 'plaatsing_2027_2'], array_keys($halfjaren));
        self::assertSame('Plaatsingen 1e helft 2027', $halfjaren['plaatsing_2027_1']['label']);
        self::assertSame('Plaatsingen 2e helft 2027', $halfjaren['plaatsing_2027_2']['label']);
        self::assertSame('2027-01-01', $halfjaren['plaatsing_2027_1']['start']);
        self::assertSame('2027-07-01', $halfjaren['plaatsing_2027_1']['einde']);
        self::assertSame('2027-07-01', $halfjaren['plaatsing_2027_2']['start']);
        self::assertSame('2028-01-01', $halfjaren['plaatsing_2027_2']['einde']);
        self::assertArrayHasKey('plaatsing_2027_2', mailHalfjaren(new DateTimeImmutable('2027-12-31')));
        self::assertArrayHasKey('plaatsing_2028_1', mailHalfjaren(new DateTimeImmutable('2028-01-01')));
    }

    public function testEersteHalfjaarVolgendJaarIsVanafOktoberBeschikbaar(): void
    {
        self::assertSame(
            ['plaatsing_2027_1', 'plaatsing_2027_2'],
            array_keys(mailHalfjaren(new DateTimeImmutable('2027-09-30 23:59:59')))
        );
        $halfjaren = mailHalfjaren(new DateTimeImmutable('2027-10-01 00:00:00'));
        self::assertSame(
            ['plaatsing_2027_1', 'plaatsing_2027_2', 'plaatsing_2028_1'],
            array_keys($halfjaren)
        );
        self::assertSame([
            'label' => 'Plaatsingen 1e helft 2028',
            'start' => '2028-01-01',
            'einde' => '2028-07-01',
            'alle_activiteiten' => true,
        ], $halfjaren['plaatsing_2028_1']);
        self::assertArrayHasKey('plaatsing_2028_1', mailHalfjaren(new DateTimeImmutable('2027-12-31')));
        self::assertSame(
            ['plaatsing_2028_1', 'plaatsing_2028_2'],
            array_keys(mailHalfjaren(new DateTimeImmutable('2028-01-01')))
        );
        $ontvangers = laadHalfjaarMailDeelnemers($this->database(), $halfjaren['plaatsing_2028_1']);
        self::assertSame([1], array_column($ontvangers, 'id'));
        self::assertSame([6], array_column($ontvangers[0]['plaatsingen'], 'activiteit_id'));
    }

    public function testOntvangersZijnUniekEnHebbenJaOfMisschienBinnenHalfjaar(): void
    {
        $pdo = $this->database();
        $halfjaren = mailHalfjaren(new DateTimeImmutable('2027-01-01'));
        $eerste = laadHalfjaarMailDeelnemers($pdo, $halfjaren['plaatsing_2027_1']);
        self::assertSame([1, 2], array_column($eerste, 'id'));
        self::assertSame(['2027-01-01', '2027-06-30'], array_column($eerste[0]['plaatsingen'], 'datum'));
        self::assertSame([2, 3], array_column($eerste[0]['plaatsingen'], 'activiteit_id'));
        self::assertSame('viool', $eerste[0]['instrument']);
        self::assertSame(['misschien', 'nee'], array_column($eerste[1]['plaatsingen'], 'status'));
        self::assertSame([0, 0], array_column($eerste[1]['plaatsingen'], 'toegelaten'));

        $tweede = laadHalfjaarMailDeelnemers($pdo, $halfjaren['plaatsing_2027_2']);
        self::assertSame([1, 3], array_column($tweede, 'id'));
        self::assertSame(['2027-07-01'], array_column($tweede[0]['plaatsingen'], 'datum'));
        self::assertSame(['2027-12-31'], array_column($tweede[1]['plaatsingen'], 'datum'));
    }

    public function testEersteHalfjaarToontOokNietBeschikbaarEnOnbekend(): void
    {
        $pdo = $this->database();
        $pdo->exec(
            'INSERT INTO activiteiten (id, datum, plaats, omschrijving) VALUES
                (7, "2027-03-01", "Stadsklooster", "Niet beschikbaar"),
                (8, "2027-04-01", "Marnixzaal", "Geen antwoord"),
                (9, "2027-05-01", "Marnixzaal", "Leeg antwoord");
             INSERT INTO activiteit_deelnemers VALUES
                (1, 7, "nee", 1, 2, "1"),
                (1, 9, "", NULL, NULL, NULL)'
        );
        $periode = mailHalfjaren(new DateTimeImmutable('2027-01-01'))['plaatsing_2027_1'];
        $deelnemers = laadHalfjaarMailDeelnemers($pdo, $periode);
        self::assertSame([1, 2], array_column($deelnemers, 'id'));
        self::assertSame([2, 7, 8, 9, 3], array_column($deelnemers[0]['plaatsingen'], 'activiteit_id'));
        self::assertSame('viool', $deelnemers[0]['instrument']);

        $activiteit = ['datum' => '2027-01-01'];
        $html = vulMailTemplate('{{plaatsing}}', $deelnemers[0], $activiteit);
        self::assertMatchesRegularExpression('/color:#2563eb;[^>]*>Niet beschikbaar</', $html);
        self::assertSame(2, substr_count($html, '>Onbekend</td>'));
        self::assertStringContainsString('Geplaatst als viool 1', $html);
        self::assertStringContainsString('Niet geplaatst', $html);
        $tekst = vulMailTemplate('{{plaatsing}}', $deelnemers[0], $activiteit, false);
        self::assertStringContainsString('Niet beschikbaar', $tekst);
        self::assertStringContainsString('Onbekend', $tekst);
    }

    public function testHalfjaarMailregistreertDeOpgenomenPlaatsingen(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec(
            'CREATE TABLE mail_tracking (token TEXT PRIMARY KEY, mailtype TEXT);
             CREATE TABLE mail_tracking_plaatsingen (
                 token TEXT, activiteit_id INTEGER, toegelaten INTEGER,
                 PRIMARY KEY (token, activiteit_id)
             );
             INSERT INTO mail_tracking VALUES ("token", NULL);'
        );

        markeerHalfjaarMailVerzonden($pdo, 'token', [
            ['activiteit_id' => 12, 'toegelaten' => 1],
            ['activiteit_id' => 13, 'toegelaten' => 0, 'status' => 'misschien'],
            ['activiteit_id' => 14, 'toegelaten' => 1, 'status' => 'nee'],
            ['activiteit_id' => 15, 'toegelaten' => null, 'status' => null],
            ['activiteit_id' => 16, 'toegelaten' => null, 'status' => ''],
            ['activiteit_id' => 17, 'toegelaten' => 0, 'status' => 'misschien', 'vraag_beschikbaar' => true],
            ['activiteit_id' => 18, 'toegelaten' => 1, 'status' => 'misschien', 'vraag_beschikbaar' => true],
        ]);

        self::assertSame(
            'halfjaar_plaatsingen',
            $pdo->query('SELECT mailtype FROM mail_tracking WHERE token = "token"')->fetchColumn()
        );
        self::assertSame(
            [['activiteit_id' => 12, 'toegelaten' => 1], ['activiteit_id' => 13, 'toegelaten' => 0]],
            $pdo->query('SELECT activiteit_id, toegelaten FROM mail_tracking_plaatsingen ORDER BY activiteit_id')->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function testMisschienMetVacatureToontBeschikbaarInPlaatsVanPlaatsingsstatus(): void
    {
        $pdo = $this->database();
        $pdo->exec(
            'INSERT INTO deelnemers VALUES (4, "Daan", "D", "daan@example.org");
             INSERT INTO instrumenten VALUES (3, "hobo");
             INSERT INTO deelnemer_instrumenten VALUES (2, 1), (2, 2), (2, 3);
             UPDATE activiteiten SET gewenste_bezetting = "0000-0000-02000" WHERE id = 2;
             UPDATE activiteiten SET gewenste_bezetting = "0000-0000-01000" WHERE id = 3;
             UPDATE activiteiten SET gewenste_bezetting = "0100-0000-00000" WHERE id IN (4, 5);
             INSERT INTO activiteit_deelnemers VALUES
                (4, 3, "ja", 1, 1, "2"),
                (2, 4, "misschien", 0, 2, NULL),
                (2, 5, "misschien", 1, NULL, NULL)'
        );
        $halfjaren = mailHalfjaren(new DateTimeImmutable('2027-01-01'));
        $eerste = laadHalfjaarMailDeelnemers($pdo, $halfjaren['plaatsing_2027_1']);
        $ada = $eerste[0];
        $bob = $eerste[1];
        self::assertArrayNotHasKey('vraag_beschikbaar', $ada['plaatsingen'][0]);
        self::assertArrayNotHasKey('vraag_beschikbaar', $ada['plaatsingen'][1]);
        self::assertTrue($bob['plaatsingen'][0]['vraag_beschikbaar']);
        $html = vulMailTemplate('{{plaatsing}}', $bob, ['datum' => '2027-01-01']);
        self::assertMatchesRegularExpression('/color:#d97706;[^>]*>Beschikbaar\?<\/td>/', $html);
        self::assertStringNotContainsString('Niet geplaatst', $html);
        self::assertStringContainsString('Beschikbaar?', vulMailTemplate('{{plaatsing}}', $bob, ['datum' => '2027-01-01'], false));
        self::assertStringContainsString('Niet geplaatst', plaatsingMailOverzicht([$ada['plaatsingen'][1]]));

        $tweede = laadHalfjaarMailDeelnemers($pdo, $halfjaren['plaatsing_2027_2']);
        $bobTweede = $tweede[1]['plaatsingen'];
        self::assertArrayNotHasKey('vraag_beschikbaar', $bobTweede[0]);
        self::assertTrue($bobTweede[1]['vraag_beschikbaar']);
        self::assertStringContainsString('Beschikbaar?', plaatsingMailOverzicht([$bobTweede[1]]));
        self::assertStringNotContainsString('Geplaatst', plaatsingMailOverzicht([$bobTweede[1]]));
    }

    public function testOngeldigeGewensteBezettingMeldtFoutBijVacaturecontrole(): void
    {
        $pdo = $this->database();
        $pdo->exec('UPDATE activiteiten SET gewenste_bezetting = "ongeldig" WHERE id = 3');
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Ongeldige gewenste bezetting voor activiteit 2027-06-30;');
        laadHalfjaarMailDeelnemers($pdo, mailHalfjaren(new DateTimeImmutable('2027-01-01'))['plaatsing_2027_1']);
    }

    public function testStrZonderAantallenGeeftGeenBerekendeStrijkersvacature(): void
    {
        $pdo = $this->database();
        $pdo->exec('UPDATE activiteiten SET gewenste_bezetting = "0000-0000-str" WHERE id = 3');
        $deelnemers = laadHalfjaarMailDeelnemers($pdo, mailHalfjaren(new DateTimeImmutable('2027-01-01'))['plaatsing_2027_1']);
        self::assertArrayNotHasKey('vraag_beschikbaar', $deelnemers[0]['plaatsingen'][1]);
        self::assertStringContainsString('Niet geplaatst', plaatsingMailOverzicht([$deelnemers[0]['plaatsingen'][1]]));
    }

    public function testOngeldigeBeschikbaarheidWordtNietStilAlsPlaatsingGeregistreerd(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE mail_tracking_plaatsingen (token TEXT, activiteit_id INTEGER, toegelaten INTEGER)');
        $this->expectException(InvalidArgumentException::class);
        markeerHalfjaarMailVerzonden($pdo, 'token', [
            ['activiteit_id' => 12, 'toegelaten' => 0, 'status' => 'ongeldig'],
        ]);
    }

    public function testPlaatsingGeeftGroenRoodPartijEnVeiligHtml(): void
    {
        $deelnemer = laadHalfjaarMailDeelnemers($this->database(), [
            'start' => '2027-01-01', 'einde' => '2027-07-01',
        ])[0];
        $activiteit = ['datum' => '2027-01-01', 'plaats' => 'Stadsklooster', 'omschrijving' => 'Mozart'];
        $html = vulMailTemplate('<p>Beste {{voornaam}}</p>{{plaatsing}}', $deelnemer, $activiteit);
        self::assertStringContainsString('<table', $html);
        self::assertStringContainsString('color:#15803d;', $html);
        self::assertStringContainsString('color:#b91c1c;', $html);
        self::assertStringContainsString('Geplaatst als viool 1', $html);
        self::assertStringContainsString('Niet geplaatst', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('{{plaatsing}}', $html);
        $tekst = mailHtmlNaarTekst($html);
        self::assertStringContainsString("Geplaatst als viool 1 | \n30-06-2027", $tekst);
        self::assertStringContainsString('Niet geplaatst', $tekst);
        $onderwerp = vulMailTemplate('{{plaatsing}}', $deelnemer, $activiteit, false);
        self::assertStringNotContainsString('<table', $onderwerp);
        self::assertStringContainsString('Geplaatst als viool 1', $onderwerp);
        self::assertStringContainsString('Niet geplaatst', $onderwerp);
    }

    public function testGmailLinkmetadataVerdwijntZonderDeKlikbestemmingTeWijzigen(): void
    {
        $activiteit = ['datum' => '2027-01-23'];
        $deelnemer = ['voornaam' => 'Ada'];
        $verwacht = '<p>Beste Ada,</p><a href="https://mozartopzaterdag.nl/2027-01-23/" target="_blank">Partijen</a>';
        foreach ([
            'data-saferedirecturl="https://www.google.com/url?q=https://mozartopzaterdag.nl/2027-01-23/&amp;source=gmail"',
            "DATA-SAFEREDIRECTURL = 'https://www.google.com/url?q=https://mozartopzaterdag.nl/2027-01-23/'",
            'data-saferedirecturl=https://www.google.com/url?q=https://mozartopzaterdag.nl/2027-01-23/',
        ] as $metadata) {
            $template = '<p>Beste {{voornaam}},</p><a ' . $metadata
                . ' href="https://mozartopzaterdag.nl/2027-01-23/" target="_blank">Partijen</a>';
            self::assertSame($verwacht, vulMailTemplate($template, $deelnemer, $activiteit));
        }
        self::assertSame($verwacht, vulMailTemplate($verwacht, $deelnemer, $activiteit));
    }

    public function testBestaandeCodesEnGeneriekeMailBlijvenWerken(): void
    {
        $activiteit = ['datum' => '2027-01-24', 'plaats' => 'Marnixzaal', 'omschrijving' => 'Mozart & Haydn'];
        $deelnemer = ['voornaam' => 'Ada & Bob', 'instrument' => 'viool', 'partij' => '2', 'email' => 'ada+test@example.org'];
        self::assertSame(
            'Ada &amp; Bob viool 2 24 januari de Marnixzaal aan het Domplein Mozart &amp; Haydn',
            vulMailTemplate('{{voornaam}} {{instrument_partij}} {{datum}} {{plaats}} {{omschrijving}}', $deelnemer, $activiteit)
        );
        self::assertSame('1 januari', nederlandseDatumZonderJaar('2027-01-01'));
        self::assertSame('31 december', nederlandseDatumZonderJaar('2027-12-31'));
        self::assertSame('Beste ... ', vulMailTemplateGeneriek('Beste {{voornaam}} {{plaatsing}}'));
        self::assertSame('', plaatsingMailOverzicht([]));
        self::assertSame("Een\nTwee", mailHtmlNaarTekst('<p>Een</p><p>Twee</p>'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginaToontKnoppenHalfjaarTemplate(): void
    {
        $halfjaren = mailHalfjaren(new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')));
        $sleutel = array_key_first($halfjaren);
        $pdo = $this->database();
        // Houd de paginatest geldig wanneer het kalenderjaar verandert.
        $jaar = substr($halfjaren[$sleutel]['start'], 0, 4);
        $pdo->exec("UPDATE activiteiten SET datum = REPLACE(datum, '2027', '$jaar')");
        $html = $this->renderPagina($pdo, $sleutel);
        foreach ($halfjaren as $halfjaar) {
            self::assertStringContainsString($halfjaar['label'], $html);
        }
        self::assertStringContainsString('2 deelnemers:', $html);
        self::assertStringContainsString('Hieronder vind je je plaatsingen', $html);
        self::assertStringContainsString('Ook ‘niet beschikbaar’ in blauw en ‘onbekend’ worden getoond.', $html);
        self::assertStringContainsString('name="doelgroep" value="' . $sleutel . '"', $html);
        self::assertStringContainsString('Testmail naar Dirkjan', $html);
        self::assertStringContainsString('{{plaatsing}}', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginaSelecteertVanafOktoberEersteHalfjaarVolgendJaar(): void
    {
        $html = $this->renderPagina(
            $this->database(),
            'plaatsing_2028_1',
            new DateTimeImmutable('2027-10-01', new DateTimeZone('Europe/Amsterdam'))
        );
        self::assertStringContainsString('name="doelgroep" value="plaatsing_2028_1">Plaatsingen 1e helft 2028</button>', $html);
        self::assertStringContainsString('1 deelnemers: Plaatsingen 1e helft 2028', $html);
        self::assertStringContainsString('Ada', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginaToontOngeldigeBezettingEnSelecteertGeenOntvangers(): void
    {
        $pdo = $this->database();
        $pdo->exec('UPDATE activiteiten SET gewenste_bezetting = "ongeldig" WHERE id = 3');
        $html = $this->renderPagina(
            $pdo,
            'plaatsing_2027_1',
            new DateTimeImmutable('2027-01-01', new DateTimeZone('Europe/Amsterdam'))
        );
        self::assertStringContainsString('Plaatsingen konden niet worden geladen: Ongeldige gewenste bezetting voor activiteit 2027-06-30;', $html);
        self::assertStringContainsString('w3-pale-yellow w3-border-orange', $html);
        self::assertStringContainsString('0 deelnemers:', $html);
        self::assertStringContainsString('data-selectie-vereist disabled', $html);
    }

    public static function serverconceptSelecties(): array
    {
        return [
            'een deelnemer' => [[2], 1],
            'geen deelnemers' => [[], 0],
        ];
    }

    #[DataProvider('serverconceptSelecties')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testServerconceptLadenBehoudtActiviteitDoelgroepEnOntvangers(array $ids, int $aantal): void
    {
        $bestand = tempnam(sys_get_temp_dir(), 'mozart-concept-');
        self::assertNotFalse($bestand);
        try {
            file_put_contents($bestand, json_encode([
                'versie' => 1,
                'activiteit_id' => 4,
                'doelgroep' => 'alle_deelnemers',
                'onderwerp' => 'Ander onderwerp',
                'bericht' => '<p>Ander bericht</p>',
            ], JSON_THROW_ON_ERROR));
            $post = [
                'actie' => 'json_laden',
                'activiteit_id' => 2,
                'doelgroep' => 'plaatsing_2027_1',
                'server_concept' => 'json:mozart-mailconcept test.json',
                'selectie_ingediend' => '1',
                'alleen_geselecteerden_tonen' => '1',
            ];
            if ($ids !== []) {
                $post['deelnemer_ids'] = $ids;
            }
            $html = $this->renderPagina(
                $this->database(),
                'plaatsing_2027_1',
                new DateTimeImmutable('2027-01-01', new DateTimeZone('Europe/Amsterdam')),
                $post,
                $bestand
            );
            self::assertStringContainsString('Het geselecteerde serverconcept is geladen.', $html);
            self::assertStringContainsString('name="activiteit_id" value="2"', $html);
            self::assertStringContainsString('name="doelgroep" value="plaatsing_2027_1"', $html);
            self::assertStringContainsString($aantal . ' geselecteerd', $html);
            self::assertStringContainsString('id="alleen-geselecteerden-tonen" type="checkbox" checked', $html);
            self::assertStringContainsString('value="Ander onderwerp"', $html);
            self::assertStringContainsString('&lt;p&gt;Ander bericht&lt;/p&gt;', $html);
            preg_match_all('/<input\s+class="deelnemer-selectie"[^>]*>/s', $html, $matches);
            $geselecteerd = array_values(array_filter($matches[0], static fn (string $input): bool => str_contains($input, 'checked')));
            self::assertCount($aantal, $geselecteerd);
            if ($ids !== []) {
                self::assertStringContainsString('value="2"', $geselecteerd[0]);
            }
        } finally {
            unlink($bestand);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginaToontLeegHalfjaarZonderMailformulier(): void
    {
        $halfjaren = mailHalfjaren(new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')));
        $pdo = $this->database();
        $pdo->exec("UPDATE activiteiten SET datum = '2000-01-01'");
        $leeg = $this->renderPagina($pdo, array_key_first($halfjaren));
        self::assertStringContainsString('Er zijn nog geen activiteiten in dit halfjaar.', $leeg);
        self::assertStringNotContainsString('id="mail-formulier"', $leeg);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginaSelecteertAlleenDeelnemersZonderOpgaveVoorVolgendJaar(): void
    {
        $jaar = (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y') + 1;
        $pdo = $this->database();
        $vorigJaar = $jaar - 1;
        $daaropvolgendJaar = $jaar + 1;
        $pdo->exec("UPDATE activiteiten SET datum =
            CASE SUBSTR(datum, 1, 4)
                WHEN '2026' THEN '$vorigJaar' || SUBSTR(datum, 5)
                WHEN '2027' THEN '$jaar' || SUBSTR(datum, 5)
                WHEN '2028' THEN '$daaropvolgendJaar' || SUBSTR(datum, 5)
            END");
        $pdo->exec("INSERT INTO deelnemers VALUES
                (4, 'Dee', 'D', 'dee@example.org'),
                (5, 'Eef', 'E', 'eef@example.org'),
                (6, 'Fie', 'F', 'fie@example.org'),
                (7, 'Gijs', 'G', 'gijs@example.org'),
                (8, 'Henk', 'H', 'henk@example.org');
            INSERT INTO deelnemer_instrumenten VALUES (4, 1), (4, 2);
            INSERT INTO activiteit_deelnemers VALUES
                (5, 1, 'ja', 0, NULL, NULL),
                (5, 6, 'nee', 0, NULL, NULL),
                (6, 2, '', 0, NULL, NULL),
                (6, 3, NULL, 0, NULL, NULL),
                (7, 5, 'misschien', 0, NULL, NULL),
                (8, 2, 'nee', 0, NULL, NULL)");

        $html = $this->renderPagina($pdo, 'beschikbaarheid_onbekend');
        self::assertStringContainsString('3 deelnemers: Beschikbaarheid voor alle activiteiten in ' . $jaar . ' onbekend', $html);
        foreach (['Dee', 'Eef', 'Fie'] as $naam) {
            self::assertStringContainsString($naam, $html);
        }
        foreach (['Ada', 'Bob', 'Cor', 'Gijs', 'Henk'] as $naam) {
            self::assertStringNotContainsString($naam, $html);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnbekendeBeschikbaarheidIsLeegZonderActiviteitenVolgendJaar(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE activiteiten SET datum = '2000-01-01'");
        $html = $this->renderPagina($pdo, 'beschikbaarheid_onbekend');
        self::assertStringContainsString('0 deelnemers: Beschikbaarheid voor alle activiteiten', $html);
        self::assertStringContainsString('is deze doelgroep leeg', $html);
    }

    private function renderPagina(
        PDO $pdo,
        string $doelgroep,
        ?DateTimeImmutable $testVandaag = null,
        array $testPost = [],
        ?string $testConceptBestand = null
    ): string
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/deelnemers_mailen.php');
        $bron = preg_replace('/^require_once .*;\r?$/m', '', $bron);
        $bron = str_replace('zorgVoorMailTrackingTabel($pdo);', '', $bron);
        $bron = str_replace("GROUP_CONCAT(DISTINCT i.naam ORDER BY i.naam SEPARATOR ', ')", "GROUP_CONCAT(DISTINCT i.naam)", $bron);
        if ($testConceptBestand !== null) {
            $bron = str_replace("return \$map . '/' . \$bestandsnaam;", 'return ' . var_export($testConceptBestand, true) . ';', $bron);
        }
        if ($testVandaag !== null) {
            $bron = str_replace(
                "\$vandaag = new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam'));",
                '$vandaag = $testVandaag;',
                $bron
            );
        }
        $oudeGet = $_GET;
        $oudePost = $_POST;
        $oudeSession = $_SESSION ?? [];
        $_GET = ['doelgroep' => $doelgroep];
        $_POST = $testPost;
        $_SESSION = [];
        ob_start();
        try {
            eval('?>' . $bron);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET = $oudeGet;
            $_POST = $oudePost;
            $_SESSION = $oudeSession;
        }
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE deelnemers (id INTEGER, voornaam TEXT, achternaam TEXT, email TEXT);
            CREATE TABLE activiteiten (id INTEGER, datum TEXT, plaats TEXT, omschrijving TEXT);
            CREATE TABLE instrumenten (id INTEGER, naam TEXT);
            CREATE TABLE deelnemer_instrumenten (deelnemer_id INTEGER, instrument_id INTEGER);
            CREATE TABLE activiteit_deelnemers (deelnemer_id INTEGER, activiteit_id INTEGER, status TEXT, toegelaten INTEGER, instrument_id INTEGER, partij TEXT);
            INSERT INTO deelnemers VALUES (1, "Ada", "A", "ada@example.org"), (2, "Bob", "B", "bob@example.org"), (3, "Cor", "C", "cor@example.org");
            INSERT INTO instrumenten VALUES (1, "viool"), (2, "cello");
            INSERT INTO activiteiten VALUES
                (1, "2026-12-31", "Stadsklooster", "Buiten periode"),
                (2, "2027-01-01", "Stadsklooster", "<script>"),
                (3, "2027-06-30", "Marnixzaal", "Haydn"),
                (4, "2027-07-01", "Stadsklooster", "Mozart"),
                (5, "2027-12-31", "Stadsklooster", "Mozart"),
                (6, "2028-01-01", "Stadsklooster", "Buiten periode");
            INSERT INTO activiteit_deelnemers VALUES
                (1, 1, "ja", 1, 1, "1"),
                (1, 2, "ja", 1, 1, "1"),
                (1, 3, "misschien", 0, 1, "2"),
                (1, 4, "ja", 1, 1, "2"),
                (1, 6, "ja", 1, 1, "1"),
                (2, 2, "misschien", 0, NULL, NULL),
                (2, 3, "nee", 0, NULL, NULL),
                (3, 2, "nee", 0, NULL, NULL),
                (3, 5, "ja", 0, NULL, NULL)');
        $pdo->exec('ALTER TABLE activiteiten ADD COLUMN gewenste_bezetting TEXT');
        return $pdo;
    }
}
