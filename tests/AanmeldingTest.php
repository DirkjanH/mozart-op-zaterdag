<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/aanmelding.inc.php';

final class AanmeldingTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testTurnstileConfiguratieKanUitServeromgevingWordenGelezen(): void
    {
        $naam = 'MOZART_TEST_TURNSTILE_CONFIG';
        $oudeWaarde = getenv($naam);
        putenv($naam . '=testwaarde');
        try {
            self::assertSame('testwaarde', aanmeldTurnstileConfiguratie($naam));
        } finally {
            putenv($oudeWaarde === false ? $naam : $naam . '=' . $oudeWaarde);
        }
    }

    public function testTurnstileVereistSuccesEnDeVerwachteHostnaam(): void
    {
        self::assertTrue(isAanmeldTurnstileResultaatGeldig([
            'success' => true,
            'hostname' => 'mozartopzaterdag.nl',
        ], 'mozartopzaterdag.nl'));
        self::assertFalse(isAanmeldTurnstileResultaatGeldig([
            'success' => false,
            'hostname' => 'mozartopzaterdag.nl',
        ], 'mozartopzaterdag.nl'));
        self::assertFalse(isAanmeldTurnstileResultaatGeldig([
            'success' => true,
            'hostname' => 'anderedomein.nl',
        ], 'mozartopzaterdag.nl'));
    }

    public function testTurnstileVerwerptOntbrekendeTokensEnConfiguratie(): void
    {
        self::assertFalse(controleerAanmeldTurnstile('', 'secret', 'mozartopzaterdag.nl'));
        self::assertFalse(controleerAanmeldTurnstile(str_repeat('x', 2049), 'secret', 'mozartopzaterdag.nl'));
        $this->expectException(RuntimeException::class);
        controleerAanmeldTurnstile('token', '', 'mozartopzaterdag.nl');
    }

    public function testFormulierwaardenWordenHersteldEnAlleenBekendeKeuzesWordenOvergenomen(): void
    {
        $hersteld = herstelAanmeldFormulier(
            ['voornaam' => 'Oude naam', 'op_de_hoogte_houden' => 1],
            [
                'voornaam' => 'Nieuwe naam',
                'achternaam' => 'Speler',
                'email' => 'speler@example.org',
                'op_de_hoogte_houden' => '0',
                'instrumenten' => ['2', '999', 'onjuist'],
                'status_10' => 'misschien',
                'status_11' => 'ongeldig',
            ],
            [2],
            [10, 11]
        );

        self::assertSame('Nieuwe naam', $hersteld['gegevens']['voornaam']);
        self::assertSame('Speler', $hersteld['gegevens']['achternaam']);
        self::assertSame(0, $hersteld['gegevens']['op_de_hoogte_houden']);
        self::assertSame([2], $hersteld['instrumenten']);
        self::assertSame([10 => 'misschien'], $hersteld['statussen']);
    }

    public function testAlleenIngevuldeBeschikbaarheidWordtVerwerkt(): void
    {
        self::assertSame(
            [1 => 'ja', 3 => 'nee', 4 => 'misschien'],
            leesAanmeldBeschikbaarheden(
                ['status_1' => 'ja', 'status_3' => 'nee', 'status_4' => 'misschien'],
                [1, 2, 3, 4]
            )
        );
        $this->expectException(InvalidArgumentException::class);
        leesAanmeldBeschikbaarheden(['status_2' => 'ongeldig'], [2]);
    }

    public function testOnbekendKanNietAlsAntwoordWordenOpgeslagen(): void
    {
        $this->expectException(InvalidArgumentException::class);
        leesAanmeldBeschikbaarheden(['status_1' => ''], [1]);
    }

    public function testAanmeldformulierToontOnbekendAlsUitgeschakeldeOptie(): void
    {
        $bron = file_get_contents(__DIR__ . '/../deelnemers_aanmelden.php');
        $begin = strpos($bron, '<?php foreach ($activiteiten as $activiteit): ?>');
        $einde = strpos($bron, '<?php endforeach; ?>', $begin) + strlen('<?php endforeach; ?>');
        $activiteiten = array_map(
            static fn (int $id): array => ['id' => $id, 'datum' => '2027-01-01', 'plaats' => 'Utrecht'],
            [1, 2, 3, 4, 5, 6]
        );
        $activiteit_statussen = [2 => 'nee', 3 => 'ja', 4 => 'misschien', 5 => '', 6 => null];
        ob_start();
        eval('?>' . substr($bron, $begin, $einde - $begin));
        $html = ob_get_clean();
        foreach (['ja', 'misschien', 'nee'] as $status) {
            self::assertDoesNotMatchRegularExpression('/<input[^>]*id="status_' . $status . '_1"[^>]*checked/', $html);
        }
        foreach ([1, 5, 6] as $id) {
            self::assertMatchesRegularExpression('/<input[^>]*id="status_onbekend_' . $id . '"[^>]*disabled[^>]*checked/', $html);
        }
        foreach ([2 => 'nee', 3 => 'ja', 4 => 'misschien'] as $id => $status) {
            self::assertMatchesRegularExpression('/<input[^>]*id="status_' . $status . '_' . $id . '"[^>]*checked/', $html);
            self::assertDoesNotMatchRegularExpression('/<input[^>]*id="status_onbekend_' . $id . '"[^>]*checked/', $html);
        }
        self::assertMatchesRegularExpression('/<label class="onbekend-label" for="status_onbekend_1"[^>]*><em>Onbekend<\/em><\/label>/', $html);
    }

    public function testOpmerkingenWordenVeiligAlsMailblokWeergegeven(): void
    {
        self::assertSame('', aanmeldOpmerkingenBlok(" \n "));
        $blok = aanmeldOpmerkingenBlok("<script>alert('x')</script>\nTweede regel");

        self::assertStringContainsString('&lt;script&gt;alert(&#039;x&#039;)&lt;/script&gt;<br />', $blok);
        self::assertStringContainsString('Tweede regel', $blok);
        self::assertStringNotContainsString('<script>', $blok);
    }

    public function testDeelnemerBewerkenDraaitWijzigingenTerugBijOpslagfout(): void
    {
        $pdo = $this->database();
        $pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-01-01');
        $pdo->exec(
            "ALTER TABLE deelnemer_instrumenten ADD COLUMN voorkeuren TEXT;
             INSERT INTO deelnemers VALUES
                (1, 'Ada', 'Speler', 'ada@example.org', NULL, NULL, NULL, NULL, 'oud', 1, '2026-01-01', NULL);
             INSERT INTO deelnemer_instrumenten (deelnemer_id, instrument_id) VALUES (1, 2);
             INSERT INTO activiteit_deelnemers (activiteit_id, deelnemer_id, status) VALUES (1, 1, 'ja');"
        );
        $id = 1;
        $activiteiten = [['id' => 1]];
        $melding = '';
        $foutmelding = '';
        $oudePost = $_POST;
        $_POST = [
            'actie' => 'opslaan', 'voornaam' => 'Ada', 'achternaam' => 'Speler',
            'email' => 'ada@example.org', 'opmerkingen' => 'nieuw',
            'op_de_hoogte_houden' => '1', 'instrumenten' => ['3'], 'status_1' => 'nee',
        ];
        $bron = file_get_contents(__DIR__ . '/../onderhoud/deelnemer_bewerken.php');
        $begin = strpos($bron, "if (isset(\$_POST['actie']) && \$_POST['actie'] === 'opslaan') {");
        $einde = strpos($bron, "\$stmt = \$pdo->prepare('SELECT * FROM deelnemers WHERE id = ?');", $begin);

        try {
            eval(substr($bron, $begin, $einde - $begin));
        } finally {
            $_POST = $oudePost;
        }

        self::assertStringContainsString('Opslaan mislukt bij beschikbaarheid opslaan:', $foutmelding);
        self::assertSame('', $melding);
        self::assertSame('oud', $pdo->query('SELECT opmerkingen FROM deelnemers WHERE id = 1')->fetchColumn());
        self::assertSame(2, (int) $pdo->query('SELECT instrument_id FROM deelnemer_instrumenten WHERE deelnemer_id = 1')->fetchColumn());
        self::assertSame('ja', $pdo->query('SELECT status FROM activiteit_deelnemers WHERE deelnemer_id = 1 AND activiteit_id = 1')->fetchColumn());
    }

    public function testDeelnemerBewerkenSlaatLegeMuzikaleErvaringOp(): void
    {
        $pdo = $this->database();
        $pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-01-01');
        $pdo->exec(
            "ALTER TABLE deelnemer_instrumenten ADD COLUMN voorkeuren TEXT;
             CREATE TRIGGER muzikale_ervaring_verplicht BEFORE UPDATE ON deelnemers
             WHEN NEW.muzikale_ervaring IS NULL BEGIN SELECT RAISE(ABORT, 'muzikale_ervaring cannot be null'); END;
             INSERT INTO deelnemers VALUES
                (1, 'Ada', 'Speler', 'ada@example.org', NULL, NULL, NULL, 'oud', 'oud', 1, '2026-01-01', NULL);
             INSERT INTO activiteit_deelnemers (activiteit_id, deelnemer_id, status) VALUES (1, 1, 'ja');"
        );
        $id = 1;
        $activiteiten = [['id' => 1]];
        $melding = '';
        $foutmelding = '';
        $oudePost = $_POST;
        $_POST = [
            'actie' => 'opslaan', 'voornaam' => 'Ada', 'achternaam' => 'Speler',
            'email' => 'ada@example.org', 'muzikale_ervaring' => '',
            'opmerkingen' => 'nieuw', 'op_de_hoogte_houden' => '1', 'status_1' => '',
        ];
        $bron = file_get_contents(__DIR__ . '/../onderhoud/deelnemer_bewerken.php');
        $begin = strpos($bron, "if (isset(\$_POST['actie']) && \$_POST['actie'] === 'opslaan') {");
        $einde = strpos($bron, "\$stmt = \$pdo->prepare('SELECT * FROM deelnemers WHERE id = ?');", $begin);

        try {
            eval(substr($bron, $begin, $einde - $begin));
        } finally {
            $_POST = $oudePost;
        }

        self::assertSame('', $foutmelding);
        self::assertSame('Deelnemer opgeslagen.', $melding);
        self::assertSame(['', 'nieuw'], $pdo->query('SELECT muzikale_ervaring, opmerkingen FROM deelnemers WHERE id = 1')->fetch(PDO::FETCH_NUM));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM activiteit_deelnemers WHERE deelnemer_id = 1 AND activiteit_id = 1')->fetchColumn());
        self::assertNotNull($pdo->query('SELECT beschikbaarheid_gewijzigd_op FROM deelnemers WHERE id = 1')->fetchColumn());
    }

    public function testNieuweInschrijvingVoegtDeelnemerEnActiviteitenToe(): void
    {
        $pdo = $this->database();

        $resultaat = verwerkAanmelding(
            $pdo,
            [
                'voornaam' => 'Ada',
                'achternaam' => 'Speler',
                'email' => 'ada@example.org',
                'telefoon' => null,
                'postcode' => null,
                'plaats' => null,
                'muzikale_ervaring' => null,
                'opmerkingen' => null,
                'op_de_hoogte_houden' => 1,
            ],
            [2],
            [1 => 'ja']
        );

        self::assertSame(1, $resultaat['deelnemer_id']);
        self::assertSame([], $resultaat['waarschuwingen']);
        self::assertSame('ja', $pdo->query('SELECT status FROM activiteit_deelnemers WHERE deelnemer_id = 1 AND activiteit_id = 1')->fetchColumn());
        self::assertNotNull($pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE deelnemer_id = 1 AND activiteit_id = 1')->fetchColumn());
        self::assertSame(2, (int) $pdo->query('SELECT instrument_id FROM deelnemer_instrumenten WHERE deelnemer_id = 1')->fetchColumn());
    }

    public function testOnbeantwoordeActiviteitenBlijvenOnbekendEnBestaandeAntwoordenBlijvenBewaard(): void
    {
        $pdo = $this->database();
        $gegevens = [
            'voornaam' => 'Ada', 'achternaam' => 'Speler', 'email' => 'ada@example.org',
            'telefoon' => null, 'postcode' => null, 'plaats' => null, 'muzikale_ervaring' => null,
            'opmerkingen' => null, 'op_de_hoogte_houden' => 1,
        ];
        $eerste = verwerkAanmelding($pdo, $gegevens, [], leesAanmeldBeschikbaarheden([
            'status_1' => 'ja', 'status_3' => 'nee',
        ], [1, 2, 3]));
        self::assertSame([1 => 'ja', 3 => 'nee'], $eerste['statussen']);
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM activiteit_deelnemers WHERE activiteit_id = 2')->fetchColumn());

        $pdo->exec("UPDATE deelnemers SET beschikbaarheid_gewijzigd_op = '2026-01-03 12:00:00'");
        $ongewijzigd = verwerkAanmelding($pdo, $gegevens, [], leesAanmeldBeschikbaarheden([], [1, 2, 3]));
        self::assertSame([1 => 'ja', 3 => 'nee'], $ongewijzigd['statussen']);
        self::assertSame('2026-01-03 12:00:00', $pdo->query('SELECT beschikbaarheid_gewijzigd_op FROM deelnemers')->fetchColumn());

        $tweede = verwerkAanmelding($pdo, $gegevens, [], leesAanmeldBeschikbaarheden([
            'status_2' => 'nee',
        ], [1, 2, 3]));
        self::assertSame([1 => 'ja', 2 => 'nee', 3 => 'nee'], $tweede['statussen']);
        self::assertSame([], $tweede['waarschuwingen']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testBevestigingsmailToontOnbekendEnBewaardeAntwoorden(): void
    {
        function nederlandseDatum(DateTimeInterface $datum): string
        {
            return $datum->format('d-m-Y');
        }

        $bron = file_get_contents(__DIR__ . '/../deelnemers_aanmelden.php');
        $begin = strpos($bron, '$beschikbaarheidRijen = [];');
        $einde = strpos($bron, '$wilOpDeHoogteGehoudenWorden =', $begin);
        $activiteiten = [
            ['id' => 1, 'datum' => '2027-01-01', 'omschrijving' => 'Een'],
            ['id' => 2, 'datum' => '2027-02-01', 'omschrijving' => 'Twee'],
            ['id' => 3, 'datum' => '2027-03-01', 'omschrijving' => 'Drie'],
        ];
        $verwerkteAanmelding = ['statussen' => [1 => 'ja', 3 => 'nee']];
        eval(substr($bron, $begin, $einde - $begin));
        self::assertStringContainsString('color:#198754">Ja</strong>', $beschikbaarheidRijen[0]);
        self::assertStringContainsString('color:#6b7280">Onbekend</strong>', $beschikbaarheidRijen[1]);
        self::assertStringContainsString('color:#dc3545">Nee</strong>', $beschikbaarheidRijen[2]);
    }

    public function testBeschikbaarheidsdatumBlijftBijJaEnMisschienEnBegintOpnieuwNaNee(): void
    {
        $pdo = $this->database();
        $gegevens = [
            'voornaam' => 'Ada', 'achternaam' => 'Speler', 'email' => 'ada@example.org',
            'telefoon' => null, 'postcode' => null, 'plaats' => null, 'muzikale_ervaring' => null,
            'opmerkingen' => null, 'op_de_hoogte_houden' => 1,
        ];
        verwerkAanmelding($pdo, $gegevens, [], [1 => 'ja', 2 => 'nee']);
        $pdo->exec("UPDATE activiteit_deelnemers SET beschikbaar_sinds = '2026-01-02 12:00:00' WHERE activiteit_id = 1");
        $pdo->exec("UPDATE deelnemers SET beschikbaarheid_gewijzigd_op = '2026-01-03 12:00:00'");
        verwerkAanmelding($pdo, $gegevens, [], [1 => 'ja', 2 => 'nee']);
        self::assertSame('2026-01-03 12:00:00', $pdo->query('SELECT beschikbaarheid_gewijzigd_op FROM deelnemers')->fetchColumn());

        verwerkAanmelding($pdo, $gegevens, [], [1 => 'misschien', 2 => 'ja']);
        self::assertNotSame('2026-01-03 12:00:00', $pdo->query('SELECT beschikbaarheid_gewijzigd_op FROM deelnemers')->fetchColumn());
        self::assertSame('2026-01-02 12:00:00', $pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE activiteit_id = 1')->fetchColumn());
        self::assertNotNull($pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE activiteit_id = 2')->fetchColumn());

        verwerkAanmelding($pdo, $gegevens, [], [1 => 'nee']);
        self::assertNull($pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE activiteit_id = 1')->fetchColumn());
        verwerkAanmelding($pdo, $gegevens, [], [1 => 'misschien']);
        self::assertNotNull($pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE activiteit_id = 1')->fetchColumn());
        self::assertNotSame('2026-01-02 12:00:00', $pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE activiteit_id = 1')->fetchColumn());

        $pdo->exec('UPDATE activiteit_deelnemers SET beschikbaar_sinds = NULL WHERE activiteit_id = 1');
        verwerkAanmelding($pdo, $gegevens, [], [1 => 'ja']);
        self::assertNull($pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE activiteit_id = 1')->fetchColumn());
    }

    public function testBeschikbaarheidsoverzichtSorteertPerInstrumentOpAanmeldmoment(): void
    {
        $pdo = $this->database();
        $pdo->sqliteCreateFunction('REGEXP', static fn ($patroon, $tekst): int => preg_match('/' . $patroon . '/i', $tekst));
        $pdo->exec(
            "CREATE TABLE instrumenten (id INTEGER PRIMARY KEY, naam TEXT);
             INSERT INTO instrumenten VALUES (1, 'Viool'), (2, 'Cello');
             INSERT INTO deelnemers (id, voornaam, achternaam) VALUES
                 (1, 'A', 'Speler'), (2, 'B', 'Speler'), (3, 'C', 'Speler'), (4, 'D', 'Speler');
             INSERT INTO activiteit_deelnemers (activiteit_id, deelnemer_id, status, toegelaten, instrument_id, partij, beschikbaar_sinds) VALUES
                 (1, 1, 'ja', 1, 1, '1', '2026-02-01 10:00:00'),
                 (1, 2, 'misschien', 1, 1, '2', '2026-01-01 10:00:00'),
                 (1, 3, 'ja', 1, 1, 'concertmeester', NULL),
                 (1, 4, 'ja', 1, 2, NULL, '2025-01-01 10:00:00');"
        );
        $bron = file_get_contents(__DIR__ . '/../onderhoud/beschikbaarheid.php');
        $begin = strpos($bron, '$filter = $toonModus');
        $einde = strpos($bron, '$stmt->execute([$activiteitId]);', $begin);
        $activiteitId = 1;
        foreach (['ja_misschien', 'toegelaten'] as $toonModus) {
            eval(substr($bron, $begin, $einde - $begin));
            $stmt->execute([$activiteitId]);
            self::assertSame([2, 1, 3, 4], array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id')));
        }
    }

    public function testBestaandeEendubbeleDeelnemersWordenSamengevoegdMetNieuweGegevens(): void
    {
        $pdo = $this->database();
        $pdo->exec(
            "INSERT INTO deelnemers VALUES
                (1, 'Oud', 'Naam', 'speler@example.org', 'oud telefoon', 'oud postcode', 'Oud', 'Oud', 'Oud', 0, '2026-01-01', NULL),
                (2, 'Andere', 'Naam', 'SPELER@example.org', 'ander telefoon', 'ander postcode', 'Ander', 'Ander', 'Ander', 0, '2026-01-02', NULL);
            INSERT INTO deelnemer_instrumenten VALUES (1, 1), (2, 2);
            INSERT INTO activiteit_deelnemers
                (activiteit_id, deelnemer_id, status, toegelaten, instrument_id, partij, uitnodiging_verstuurd_op)
            VALUES
                (1, 1, 'ja', 1, 1, '1', NULL),
                (2, 2, 'ja', 1, 2, '2', '2026-01-01'),
                (3, 1, 'ja', 0, 1, '1', NULL),
                (4, 1, 'misschien', 0, 1, '1', NULL),
                (4, 2, 'ja', 1, 2, '2', NULL);
            INSERT INTO deelnemer_wijzigingen VALUES (2, '2026-01-02');
            INSERT INTO mail_tracking VALUES ('token', 2, 2, 'speler@example.org', NULL, NULL);"
        );
        $pdo->exec("UPDATE activiteit_deelnemers SET beschikbaar_sinds = '2026-01-01 10:00:00' WHERE activiteit_id = 2");

        $resultaat = verwerkAanmelding(
            $pdo,
            [
                'voornaam' => 'Nieuw',
                'achternaam' => 'Gegeven',
                'email' => 'Speler@example.org',
                'telefoon' => 'nieuw telefoon',
                'postcode' => 'nieuw postcode',
                'plaats' => 'Utrecht',
                'muzikale_ervaring' => 'nieuw',
                'opmerkingen' => 'nieuw',
                'op_de_hoogte_houden' => 1,
            ],
            [3],
            [1 => 'ja', 2 => 'misschien', 3 => 'nee', 4 => 'nee']
        );

        self::assertSame(1, $resultaat['deelnemer_id']);
        self::assertCount(2, $resultaat['waarschuwingen']);
        self::assertSame('misschien', $resultaat['waarschuwingen'][0]['nieuwe_status']);
        self::assertSame('nee', $resultaat['waarschuwingen'][1]['nieuwe_status']);
        self::assertSame(
            ['Nieuw', 'Gegeven', 'Speler@example.org', 'nieuw telefoon', 'nieuw postcode', 'Utrecht', 'nieuw', 'nieuw', 1],
            $pdo->query('SELECT voornaam, achternaam, email, telefoon, postcode, plaats, muzikale_ervaring, opmerkingen, op_de_hoogte_houden FROM deelnemers WHERE id = 1')->fetch(PDO::FETCH_NUM)
        );
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM deelnemers')->fetchColumn());
        self::assertSame([3], array_map('intval', $pdo->query('SELECT instrument_id FROM deelnemer_instrumenten WHERE deelnemer_id = 1')->fetchAll(PDO::FETCH_COLUMN)));
        self::assertSame('misschien', $pdo->query('SELECT status FROM activiteit_deelnemers WHERE activiteit_id = 2 AND deelnemer_id = 1')->fetchColumn());
        self::assertSame('2026-01-01', $pdo->query('SELECT uitnodiging_verstuurd_op FROM activiteit_deelnemers WHERE activiteit_id = 2 AND deelnemer_id = 1')->fetchColumn());
        self::assertSame('2026-01-01 10:00:00', $pdo->query('SELECT beschikbaar_sinds FROM activiteit_deelnemers WHERE activiteit_id = 2 AND deelnemer_id = 1')->fetchColumn());
        self::assertSame(1, (int) $pdo->query('SELECT deelnemer_id FROM mail_tracking WHERE token = "token"')->fetchColumn());
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM deelnemer_wijzigingen WHERE deelnemer_id = 1')->fetchColumn());
    }

    public function testWaarschuwtNietVoorNietIngedeeldeJaOfEenBestaandeMisschien(): void
    {
        $pdo = $this->database();
        $pdo->exec(
            "INSERT INTO deelnemers VALUES
                (1, 'Ada', 'Speler', 'ada@example.org', NULL, NULL, NULL, NULL, NULL, 1, '2026-01-01', NULL);
            INSERT INTO activiteit_deelnemers
                (activiteit_id, deelnemer_id, status, toegelaten, instrument_id, partij, uitnodiging_verstuurd_op)
            VALUES
                (1, 1, 'ja', 0, NULL, NULL, NULL),
                (2, 1, 'misschien', 1, NULL, NULL, NULL);"
        );

        $resultaat = verwerkAanmelding(
            $pdo,
            [
                'voornaam' => 'Ada',
                'achternaam' => 'Speler',
                'email' => 'ada@example.org',
                'telefoon' => null,
                'postcode' => null,
                'plaats' => null,
                'muzikale_ervaring' => null,
                'opmerkingen' => null,
                'op_de_hoogte_houden' => 1,
            ],
            [],
            [1 => 'nee', 2 => 'nee']
        );

        self::assertSame([], $resultaat['waarschuwingen']);
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(
            'CREATE TABLE deelnemers (
                id INTEGER PRIMARY KEY AUTOINCREMENT, voornaam TEXT, achternaam TEXT, email TEXT,
                telefoon TEXT, postcode TEXT, plaats TEXT, muzikale_ervaring TEXT, opmerkingen TEXT,
                op_de_hoogte_houden INTEGER, laatst_gewijzigd_op TEXT, beschikbaarheid_gewijzigd_op TEXT
            );
            CREATE TABLE deelnemer_instrumenten (deelnemer_id INTEGER, instrument_id INTEGER);
            CREATE TABLE activiteit_deelnemers (
                activiteit_id INTEGER, deelnemer_id INTEGER, status TEXT, toegelaten INTEGER,
                instrument_id INTEGER, partij TEXT, uitnodiging_verstuurd_op TEXT, beschikbaar_sinds TEXT,
                PRIMARY KEY (activiteit_id, deelnemer_id)
            );
            CREATE TABLE activiteiten (id INTEGER PRIMARY KEY, datum TEXT, plaats TEXT, omschrijving TEXT);
            CREATE TABLE deelnemer_wijzigingen (deelnemer_id INTEGER PRIMARY KEY, gemarkeerd_op TEXT);
            CREATE TABLE mail_tracking (
                token TEXT PRIMARY KEY, activiteit_id INTEGER, deelnemer_id INTEGER, email TEXT,
                verzonden_op TEXT, geopend_op TEXT
            );
            INSERT INTO activiteiten VALUES
                (1, "2027-01-01", "Utrecht", "Activiteit een"),
                (2, "2027-02-01", "Utrecht", "Activiteit twee"),
                (3, "2027-03-01", "Utrecht", "Activiteit drie"),
                (4, "2027-04-01", "Utrecht", "Activiteit vier");'
        );
        return $pdo;
    }
}
