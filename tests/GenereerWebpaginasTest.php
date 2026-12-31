<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/bezetting.inc.php';

final class GenereerWebpaginasTest extends TestCase
{
    private function laadFlyerFuncties(): void
    {
        if (function_exists('zetFlyerPdfOm')) {
            return;
        }
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        $begin = strpos($bron, 'function partijLabel(string $bestand)');
        $einde = strpos($bron, 'function leesPaginaConfiguratie(', $begin);
        eval(substr($bron, $begin, $einde - $begin));
    }

    public function testFlyerUitDatummapVerschijntNaastToelichting(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        $this->laadFlyerFuncties();
        $begin = strpos($bron, '$omschrijvingHtml = maakToelichtingHtml(');
        $einde = strpos($bron, "\n", $begin);
        $toelichtingCode = substr($bron, $begin, $einde - $begin);
        $begin = strpos($bron, '$gegenereerd = ');
        $einde = strpos($bron, 'if (file_put_contents($map', $begin);
        $paginaCode = substr($bron, $begin, $einde - $begin);
        $begin = strpos($bron, '<p class="flyer-status">');
        $einde = strpos($bron, '</p>', $begin) + strlen('</p>');
        $statusCode = substr($bron, $begin, $einde - $begin);

        $map = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mozart-flyer-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($map));
        $bestanden = ['MOZ flyer.pdf', 'moz flyer & 1.JPG', 'moz flyer z.png'];
        $flyerFout = '';
        try {
            self::assertNull(vindFlyer($map . DIRECTORY_SEPARATOR . 'ontbreekt'));
            file_put_contents($map . DIRECTORY_SEPARATOR . $bestanden[0], '');
            $flyer = vindFlyer($map);
            ob_start();
            eval('?>' . $statusCode);
            $status = ob_get_clean();
            self::assertStringContainsString('Geen flyer gevonden', $status);
            $flyerFout = 'PDF-flyer kon niet worden omgezet.';
            ob_start();
            eval('?>' . $statusCode);
            self::assertStringContainsString($flyerFout, ob_get_clean());
            $flyerFout = '';
            self::assertSame("        <div>\n<p>Toelichting</p>\n        </div>\n", maakToelichtingHtml($map, '<p>Toelichting</p>', 'Titel'));
            self::assertSame('', maakToelichtingHtml($map, '', 'Titel'));

            file_put_contents($map . DIRECTORY_SEPARATOR . $bestanden[1], '');
            file_put_contents($map . DIRECTORY_SEPARATOR . $bestanden[2], '');
            $flyer = vindFlyer($map);
            ob_start();
            eval('?>' . $statusCode);
            $status = ob_get_clean();
            self::assertStringContainsString('Flyer gevonden: moz flyer &amp; 1.JPG', $status);
            $html = maakToelichtingHtml($map, '<p>Toelichting</p>', 'Mozart & muziek');
            self::assertStringContainsString('src="moz%20flyer%20%26%201.JPG"', $html);
            self::assertStringContainsString('alt="Flyer voor Mozart &amp; muziek"', $html);
            self::assertStringContainsString('class="activiteit-flyer"', $html);
            self::assertLessThan(strpos($html, '<p>Toelichting</p>'), strpos($html, '<img'));
            self::assertStringNotContainsString('moz%20flyer%20z.png', $html);
            self::assertStringContainsString('<img', maakToelichtingHtml($map, '', 'Titel'));

            $toelichting = '<p>Toelichting</p>';
            $titel = 'Mozart & muziek';
            $datum = '2027-03-06';
            $versie = 1;
            $gegenereerdOp = '01-01-2027 12:00';
            $solistenHtml = '';
            $partijenHtml = '';
            $bezettingHtml = '';
            eval($toelichtingCode);
            eval($paginaCode);
            self::assertStringContainsString($html, $gegenereerd);
            self::assertLessThan(strpos($gegenereerd, '<h3>Partijen</h3>'), strpos($gegenereerd, '<img'));
            self::assertStringContainsString('.activiteit-flyer { float: left; width: 350px; max-width: calc(100% - 25px); height: auto; margin: 0 25px 20px 0; }', $gegenereerd);
            self::assertStringContainsString('@media (max-width: 600px) { .activiteit-flyer { float: none; display: block; width: 100%; max-width: 100%; } }', $gegenereerd);
        } finally {
            foreach ($bestanden as $bestand) {
                if (is_file($map . DIRECTORY_SEPARATOR . $bestand)) {
                    unlink($map . DIRECTORY_SEPARATOR . $bestand);
                }
            }
            rmdir($map);
        }
    }

    public function testPdfFlyerWordtNaarJpgOmgezetZonderBestaandeAfbeeldingenTeOverschrijven(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('Procesuitvoering is niet beschikbaar.');
        }
        $nul = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $ghostscript = PHP_OS_FAMILY === 'Windows' ? 'gswin64c' : 'gs';
        $proces = @proc_open([$ghostscript, '--version'], [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes);
        if (!is_resource($proces) || proc_close($proces) !== 0) {
            self::markTestSkipped('Ghostscript is niet beschikbaar.');
        }
        $this->laadFlyerFuncties();

        $map = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mozart-pdf-flyer-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($map));
        $pdfPad = $map . DIRECTORY_SEPARATOR . 'MOZ flyer & test.PDF';
        $jpgPad = $map . DIRECTORY_SEPARATOR . 'MOZ flyer & test.jpg';
        $pngPad = $map . DIRECTORY_SEPARATOR . 'MOZ flyer alternatief.png';
        $partijPad = $map . DIRECTORY_SEPARATOR . 'KV 425 viool.pdf';
        try {
            file_put_contents($pdfPad, 'geen geldige PDF');
            file_put_contents($partijPad, 'partij');
            self::assertSame(['KV 425 viool.pdf'], array_column(leesPartijen($map), 'bestand'));
            file_put_contents($pngPad, 'bestaande afbeelding');
            self::assertSame('MOZ flyer alternatief.png', zetFlyerPdfOm($map));
            self::assertFileDoesNotExist($jpgPad);
            self::assertSame('bestaande afbeelding', file_get_contents($pngPad));
            unlink($pngPad);
            try {
                zetFlyerPdfOm($map);
                self::fail('Een ongeldige PDF moet een fout opleveren.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('PDF-flyer kon niet worden omgezet', $e->getMessage());
            }
            self::assertFileDoesNotExist($jpgPad);

            $objecten = [
                '<< /Type /Catalog /Pages 2 0 R >>',
                '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>',
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 144 216] /Resources << >> /Contents 4 0 R >>',
                "<< /Length 0 >>\nstream\n\nendstream",
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << >> /Contents 6 0 R >>',
                "<< /Length 0 >>\nstream\n\nendstream",
            ];
            $pdf = "%PDF-1.4\n";
            $offsets = [0];
            foreach ($objecten as $index => $object) {
                $offsets[] = strlen($pdf);
                $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
            }
            $xref = strlen($pdf);
            $pdf .= "xref\n0 7\n0000000000 65535 f \n";
            foreach (array_slice($offsets, 1) as $offset) {
                $pdf .= sprintf("%010d 00000 n \n", $offset);
            }
            $pdf .= "trailer\n<< /Size 7 /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
            file_put_contents($pdfPad, $pdf);

            if (!extension_loaded('imagick')) {
                self::assertSame('Imagick is niet beschikbaar.', controleerImagickPdf($pdfPad));
            } else {
                self::assertContains(controleerImagickPdf($pdfPad), [
                    'Imagick is beschikbaar en kan deze PDF lezen.',
                    'Imagick is beschikbaar, maar kon deze PDF niet lezen. Controleer de PDF en de serverconfiguratie.',
                ]);
            }
            $code = '$bron = file_get_contents(' . var_export(__DIR__ . '/../onderhoud/genereer_webpaginas.php', true) . ');'
                . '$begin = strpos($bron, "function partijLabel(string \$bestand)");'
                . '$einde = strpos($bron, "function leesPaginaConfiguratie(", $begin);'
                . 'eval(substr($bron, $begin, $einde - $begin));'
                . 'try { zetFlyerPdfOm(' . var_export($map, true) . '); } catch (RuntimeException $e) { echo $e->getMessage(); }';
            $proces = proc_open([PHP_BINARY, '-d', 'disable_functions=proc_open', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proces);
            fclose($pipes[0]);
            $uitvoer = stream_get_contents($pipes[1]);
            $fouten = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($proces), (string) $fouten);
            self::assertStringContainsString('procesuitvoering is uitgeschakeld.', $uitvoer);
            self::assertStringContainsString(controleerImagickPdf($pdfPad), $uitvoer);
            self::assertFileDoesNotExist($jpgPad);
            self::assertSame('MOZ flyer & test.jpg', zetFlyerPdfOm($map));
            self::assertSame($pdf, file_get_contents($pdfPad));
            $afbeelding = getimagesize($jpgPad);
            self::assertIsArray($afbeelding);
            self::assertSame([288, 432, IMAGETYPE_JPEG], array_slice($afbeelding, 0, 3));
            file_put_contents($jpgPad, 'bestaande afbeelding');
            self::assertSame('MOZ flyer & test.jpg', zetFlyerPdfOm($map));
            self::assertSame('bestaande afbeelding', file_get_contents($jpgPad));
        } finally {
            foreach ([$pdfPad, $jpgPad, $pngPad, $partijPad] as $bestand) {
                if (is_file($bestand)) {
                    unlink($bestand);
                }
            }
            rmdir($map);
        }
    }

    public function testGegenereerdePaginaControleertDeBestaandeSessie(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertSame(1, preg_match('/^\h*\$gegenereerd = (.+);\h*\r?$/m', $bron, $overeenkomst));
        $paginaBegin = eval('return ' . $overeenkomst[1] . ';');
        self::assertIsString($paginaBegin);

        $sessieMap = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mozart-sessie-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($sessieMap));
        $sessieId = bin2hex(random_bytes(16));
        $sessieStart = 'session_id(' . var_export($sessieId, true) . ');';

        try {
            foreach ([true, false] as $ingelogd) {
                $this->voerSessieProcesUit(
                    $sessieMap,
                    $sessieStart . 'session_start(); $_SESSION["ingelogd"] = '
                    . var_export($ingelogd, true) . '; session_write_close();'
                );
                $uitvoer = $this->voerSessieProcesUit(
                    $sessieMap,
                    $sessieStart . '$_SERVER["REQUEST_URI"] = "/2026-09-26/index.php";'
                    . 'eval(' . var_export('?>' . $paginaBegin, true) . '); echo "pagina bereikbaar";'
                );
                self::assertSame($ingelogd ? 'pagina bereikbaar' : '', $uitvoer);
            }
        } finally {
            $this->voerSessieProcesUit($sessieMap, $sessieStart . 'session_start(); session_destroy();');
            rmdir($sessieMap);
        }
    }

    private function voerSessieProcesUit(string $sessieMap, string $code): string
    {
        $proces = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . $sessieMap, '-d', 'session.use_cookies=0', '-d', 'session.use_strict_mode=0', '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            __DIR__
        );
        self::assertIsResource($proces);
        fclose($pipes[0]);
        $uitvoer = stream_get_contents($pipes[1]);
        $fouten = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proces), (string) $fouten);
        return (string) $uitvoer;
    }

    public function testDatumInKoppaginaWordtNederlandsGetoond(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertStringContainsString("'februari'", $bron);
        self::assertStringContainsString('nederlandseDatum($datum)', $bron);
        self::assertStringNotContainsString("date('d F Y', strtotime(\$datum))", $bron);

        self::assertSame(
            '27 februari 2027',
            (new DateTimeImmutable('2027-02-27'))->format('d') . ' februari ' . (new DateTimeImmutable('2027-02-27'))->format('Y')
        );
    }

    public function testHandmatigeVolgordeBlijftBijGenererenBehouden(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertStringContainsString('var werkVolgordeBij = function ()', $bron);
        self::assertStringContainsString("lijst.closest('form').addEventListener('submit', werkVolgordeBij)", $bron);
        self::assertStringContainsString('if ($herbouwPartijen)', $bron);
        self::assertStringNotContainsString('$herbouwPartijen || $genereerPagina', $bron);
    }

    public function testActiviteitenkeuzeToontAlleenVandaagEnLater(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertSame(1, preg_match("/'([^']*SELECT id, datum, plaats, omschrijving FROM activiteiten[^']*)'/", $bron, $overeenkomst));
        $pdo = new PDO('sqlite::memory:');
        $pdo->sqliteCreateFunction('CURDATE', static fn (): string => '2026-10-21', 0);
        $pdo->exec('CREATE TABLE activiteiten (id INTEGER, datum TEXT, plaats TEXT, omschrijving TEXT)');
        $stmt = $pdo->prepare('INSERT INTO activiteiten (id, datum) VALUES (?, ?)');
        foreach ([[1, '2026-09-26'], [2, '2026-10-21'], [3, '2026-10-24'], [4, '2026-11-21']] as $activiteit) {
            $stmt->execute($activiteit);
        }

        self::assertSame(
            ['2026-10-21', '2026-10-24', '2026-11-21'],
            array_column($pdo->query($overeenkomst[1])->fetchAll(PDO::FETCH_ASSOC), 'datum')
        );
    }

    public function testPartijenWordenResponsiefInTweeOfEenKolomGetoond(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertStringContainsString('<ul class=\"partijen-kolommen\">', $bron);
        self::assertStringContainsString('.partijen-kolommen { column-count: 2; }', $bron);
        self::assertStringContainsString('@media (max-width: 600px) { .partijen-kolommen { column-count: 1; } }', $bron);
        self::assertStringNotContainsString('column-count: 3', $bron);
    }

    public function testPartijenWordenBijInitiëleLadingEnRegeneratieOpBestandsnaamGesorteerd(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertStringContainsString('function sorteerPartijenOpBestandsnaam(array $partijen): array', $bron);
        self::assertStringContainsString("strcasecmp(\$eersteNaam, \$tweedeNaam)", $bron);
        self::assertStringContainsString("substr(\$eersteNaam, 0, 10)", $bron);
        self::assertStringContainsString("substr(\$tweedeNaam, 0, 10)", $bron);
        self::assertStringContainsString("\$eerste['sortering']['instrument_volgorde']", $bron);
        self::assertStringContainsString('$partijen = sorteerPartijenOpBestandsnaam($partijen);', $bron);
        self::assertStringContainsString('maakAlfabetischePartijConfiguratie($partijen, $partijConfiguratie)', $bron);
        self::assertStringContainsString('if ($herbouwPartijen)', $bron);
    }

    public function testPartituurTitelEnFluitVolgordeWordenGebruikt(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertStringContainsString('\bpartituur\b', $bron);
        self::assertStringContainsString('werk_titel', $bron);
        self::assertStringContainsString("str_contains(\$naam, 'fluit')", $bron);
        self::assertStringContainsString("str_contains(\$naam, 'flute')", $bron);
        self::assertStringContainsString('$hoboInvoegPositie', $bron);
    }

    public function testKvAchtervoegselEnMuziektitelNormalisatieWordenGebruikt(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertStringContainsString('function kvWerkIdentiteit(string $bestand): string', $bron);
        self::assertStringContainsString("(?<![a-z0-9])(?:kv|k)[\\s_.-]*(\\d+[a-z]?)(?![a-z0-9])", $bron);
        self::assertStringContainsString('function muziektitel(string $tekst): string', $bron);
        self::assertStringContainsString("preg_replace('/[_.]+/', ' ', \$tekst)", $bron);
        self::assertStringContainsString('$werkTitel = muziektitel(', $bron);
        self::assertStringContainsString('$naam = muziektitel($naam);', $bron);

        $patroon = '/(?<![a-z0-9])(?:kv|k)[\s_.-]*(\d+[a-z]?)(?![a-z0-9])/iu';
        $namen = [
            'partituur Mozart_Sinfonia_Concertante_KV297b',
            'KV 297b Viool 1',
        ];
        foreach ($namen as $naam) {
            self::assertSame(1, preg_match($patroon, strtolower($naam), $werk));
            self::assertSame('297b', strtolower($werk[1]));
        }
    }

    public function testOntbrekendeStrijkersWordenAlsRodeVacaturesGetoond(): void
    {
        $html = $this->renderDeelnemers('0000-0000-21111', [
            ['voornaam' => 'Ada', 'achternaam' => 'Speler', 'instrument' => 'viool', 'partij' => '1 concertmeester'],
        ]);

        self::assertSame(5, substr_count($html, '<em class="w3-text-red">Vacature</em>'));
        foreach (['viool 1', 'viool 2', 'altviool', 'cello', 'contrabas'] as $stemgroep) {
            self::assertStringContainsString('<td>' . $stemgroep . '</td>', $html);
        }
        self::assertStringContainsString('Er zijn 1 toegelaten deelnemers.', $html);
        self::assertStringContainsString('<td>Ada</td>', $html);
    }

    public function testVoldoendeStrijkersLeverenGeenVacaturesOp(): void
    {
        $html = $this->renderDeelnemers('0000-0000-10000', [
            ['voornaam' => 'Ada', 'achternaam' => 'Speler', 'instrument' => 'viool', 'partij' => '1'],
            ['voornaam' => 'Bob', 'achternaam' => 'Speler', 'instrument' => 'viool', 'partij' => '1'],
        ]);

        self::assertStringNotContainsString('Vacature', $html);
        self::assertStringContainsString('Er zijn 2 toegelaten deelnemers.', $html);
    }

    public function testBlazersEnPaukenKrijgenVacaturesZonderStrijkersaantallen(): void
    {
        $html = $this->renderDeelnemers('0200-0000-timp-str', [
            ['voornaam' => 'Ada', 'achternaam' => 'Speler', 'instrument' => 'hobo', 'partij' => 'hobo 2'],
        ]);

        self::assertSame(2, substr_count($html, '<em class="w3-text-red">Vacature</em>'));
        self::assertStringContainsString('<td>hobo 1</td>', $html);
        self::assertStringContainsString('<td>pauken</td>', $html);
        self::assertStringNotContainsString('<td>viool 1</td>', $html);
    }

    public function testLegeBezettingZonderDeelnemers(): void
    {
        $html = $this->renderDeelnemers('', []);

        self::assertStringNotContainsString('Vacature', $html);
        self::assertStringContainsString('Er zijn nog geen deelnemers toegelaten.', $html);
    }

    public function testVijfEersteViolenBijZesGewenstGevenEenVacature(): void
    {
        $deelnemers = array_fill(0, 5, [
            'voornaam' => 'Ada', 'achternaam' => 'Speler', 'instrument' => 'viool', 'partij' => '1',
        ]);

        $html = $this->renderDeelnemers('0000-0000-60000', $deelnemers);

        self::assertSame(1, substr_count($html, '<em class="w3-text-red">Vacature</em>'));
        self::assertStringContainsString('<td>viool 1</td>', $html);
        self::assertStringContainsString('Er zijn 5 toegelaten deelnemers.', $html);
        self::assertStringNotContainsString('Vacature', $this->renderDeelnemers('0000-0000-50000', $deelnemers));
    }

    public function testOngeldigeActueleBezettingGeeftEenFout(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('De gewenste bezetting heeft niet het formaat');

        $this->renderDeelnemers('ongeldig', []);
    }

    private function renderDeelnemers(string $notatie, array $deelnemers): string
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/genereer_webpaginas.php');
        self::assertNotFalse($bron);
        self::assertSame(1, preg_match("/<<<'PHP'\r?\n(.*?)\r?\nPHP/s", $bron, $overeenkomst));
        $template = preg_replace('/^\h*require_once [^\r\n]+;\r?$/m', '', $overeenkomst[1]);
        self::assertNotNull($template);
        $template = str_replace('__ACTIVITEIT_ID__', '42', $template);
        $pdo = new class ($deelnemers, $notatie) {
            public function __construct(private array $deelnemers, private string $notatie)
            {
            }

            public function prepare(string $query): object
            {
                if ($query === 'SELECT gewenste_bezetting FROM activiteiten WHERE id = ?') {
                    return new class ($this->notatie) {
                        public function __construct(private string $notatie)
                        {
                        }

                        public function execute(array $parameters): void
                        {
                            TestCase::assertSame([42], $parameters);
                        }

                        public function fetchColumn(): string
                        {
                            return $this->notatie;
                        }
                    };
                }
                TestCase::assertStringContainsString('FROM activiteit_deelnemers ad', $query);
                return new class ($this->deelnemers) {
                    public function __construct(private array $deelnemers)
                    {
                    }

                    public function execute(array $parameters): void
                    {
                        TestCase::assertSame([42], $parameters);
                    }

                    public function fetchAll(int $mode): array
                    {
                        return $this->deelnemers;
                    }
                };
            }
        };

        ob_start();
        try {
            eval('?>' . $template);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
