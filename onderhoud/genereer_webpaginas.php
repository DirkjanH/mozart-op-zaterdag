<?php
require_once __DIR__ . '/../includes/inloggen.php';
require_once __DIR__ . '/../connections/MozartopZaterdag.php';
require_once __DIR__ . '/../includes/bezetting.inc.php';
require_once __DIR__ . '/../includes/csrf.php';

$melding = '';
$voorbeeldPartijen = [];

$activiteiten = $pdo->query(
    'SELECT id, datum, plaats, omschrijving FROM activiteiten WHERE datum >= CURDATE() ORDER BY datum'
)->fetchAll(PDO::FETCH_ASSOC);
$instrumenten = $pdo->query("SELECT id, naam FROM instrumenten ORDER BY CASE WHEN LOWER(TRIM(naam)) = 'pauken' THEN COALESCE((SELECT MIN(i2.id) FROM instrumenten i2 WHERE LOWER(TRIM(i2.naam)) LIKE 'trompet%'), id) ELSE id END, CASE WHEN LOWER(TRIM(naam)) = 'pauken' THEN 1 ELSE 0 END, id")->fetchAll(PDO::FETCH_ASSOC);
$fluiten = array_values(array_filter($instrumenten, static function (array $instrument): bool {
    $naam = strtolower(trim($instrument['naam']));
    return str_contains($naam, 'fluit') || str_contains($naam, 'flute');
}));
$instrumenten = array_values(array_filter($instrumenten, static function (array $instrument): bool {
    $naam = strtolower(trim($instrument['naam']));
    return !str_contains($naam, 'fluit') && !str_contains($naam, 'flute');
}));
$hoboInvoegPositie = null;
foreach ($instrumenten as $index => $instrument) {
    $naam = strtolower(trim($instrument['naam']));
    if ($naam === 'hobo' || $naam === 'oboe' || str_starts_with($naam, 'hobo ') || str_starts_with($naam, 'oboe ')) {
        $hoboInvoegPositie = $index;
        break;
    }
}
if ($fluiten !== [] && $hoboInvoegPositie !== null) {
    array_splice($instrumenten, $hoboInvoegPositie, 0, $fluiten);
}
$hoorns = array_values(array_filter($instrumenten, static fn (array $instrument): bool => strtolower(trim($instrument['naam'])) === 'hoorn'));
$instrumenten = array_values(array_filter($instrumenten, static fn (array $instrument): bool => strtolower(trim($instrument['naam'])) !== 'hoorn'));
if ($hoorns !== []) {
    $invoegPositie = null;
    foreach ($instrumenten as $index => $instrument) {
        if (strtolower(trim($instrument['naam'])) === 'fagot') {
            $invoegPositie = $index + 1;
        }
    }
    if ($invoegPositie === null) {
        foreach ($instrumenten as $index => $instrument) {
            if (str_starts_with(strtolower(trim($instrument['naam'])), 'trompet')) {
                $invoegPositie = $index;
                break;
            }
        }
    }
    array_splice($instrumenten, $invoegPositie ?? count($instrumenten), 0, $hoorns);
}

$activiteitId = (int) ($_POST['activiteit_id'] ?? $_GET['activiteit_id'] ?? 0);
$betekendeBestanden = array_map('basename', $_POST['betekend'] ?? []);
if ($activiteitId === 0 && $activiteiten !== []) {
    $activiteitId = (int) $activiteiten[0]['id'];
}

function partijLabel(string $bestand): string
{
    $naam = pathinfo($bestand, PATHINFO_FILENAME);
    $naam = muziektitel($naam);
    $naam = preg_replace('/-+/', ' ', $naam);
    $naam = preg_replace('/\s+/', ' ', $naam);
    return trim($naam);
}

function muziektitel(string $tekst): string
{
    $tekst = preg_replace('/[_.]+/', ' ', $tekst);
    $tekst = preg_replace('/\s+/', ' ', $tekst);
    return trim((string) $tekst);
}

function kvWerkIdentiteit(string $bestand): string
{
    $naam = strtolower(pathinfo($bestand, PATHINFO_FILENAME));
    preg_match('/(?<![a-z0-9])(?:kv|k)[\s_.-]*(\d+[a-z]?)(?![a-z0-9])/iu', $naam, $werk);
    return strtolower(preg_replace('/\s+/', '', (string) ($werk[1] ?? '')));
}

function zonderPdfExtensie(string $label): string
{
    return trim((string) preg_replace('/\.pdf$/i', '', trim($label)));
}

function nederlandseDatum(string $datum): string
{
    $maanden = [
        1 => 'januari',
        2 => 'februari',
        3 => 'maart',
        4 => 'april',
        5 => 'mei',
        6 => 'juni',
        7 => 'juli',
        8 => 'augustus',
        9 => 'september',
        10 => 'oktober',
        11 => 'november',
        12 => 'december',
    ];
    $datumObject = new DateTimeImmutable($datum);
    return $datumObject->format('d') . ' ' . $maanden[(int) $datumObject->format('n')] . ' ' . $datumObject->format('Y');
}

function isStrijkerPartij(string $bestand): bool
{
    return (bool) preg_match('/viool|violin|altviool|viola|cello|contrabas|double.?bass|strijk/i', $bestand);
}

function isPartituur(string $bestand): bool
{
    return (bool) preg_match('/(?:^|[\s_-])partituur(?:[\s_-]|$)/i', pathinfo($bestand, PATHINFO_FILENAME));
}

function instrumentZoektermen(string $instrument): array
{
    $termen = [strtolower($instrument)];
    $varianten = [
        'viool' => ['violin'],
        'altviool' => ['viola'],
        'cello-bas' => ['cello'],
        'hobo' => ['oboe'],
        'fluit' => ['flute', 'dwarsfluit'],
        'dwarsfluit' => ['flute', 'fluit'],
        'flute' => ['fluit', 'dwarsfluit'],
        'hoorn' => ['corno', 'horn'],
        'fagot' => ['bassoon'],
        'contrabas' => ['double bass'],
    ];
    return array_merge($termen, $varianten[strtolower($instrument)] ?? []);
}

function partijSorteerGegevens(string $bestand, array $instrumenten): array
{
    $naam = strtolower(pathinfo($bestand, PATHINFO_FILENAME));
    $instrumentVolgorde = count($instrumenten) + 1;
    $langsteOvereenkomst = 0;
    foreach ($instrumenten as $volgorde => $instrument) {
        foreach (instrumentZoektermen((string) $instrument['naam']) as $zoekterm) {
            if (str_contains($naam, $zoekterm) && strlen($zoekterm) > $langsteOvereenkomst) {
                $instrumentVolgorde = $volgorde;
                $langsteOvereenkomst = strlen($zoekterm);
            }
        }
    }
    preg_match('/(?:viool|violin|oboe|hobo|fluit|flute|dwarsfluit|corno|hoorn|viola|altviool|cello|fagot|bassoon)\s*[_ .-]*(\d+|i{1,3})/i', $naam, $nummer);
    $partijNummer = strtolower($nummer[1] ?? '0');
    $partijNummer = match ($partijNummer) {
        'i' => 1,
        'ii' => 2,
        'iii' => 3,
        default => (int) $partijNummer,
    };
    $werkIdentiteit = kvWerkIdentiteit($bestand);
    $werkTitel = '';
    if (isPartituur($bestand)) {
        preg_match('/\bpartituur\b\s*[-–—_:]*\s*(.+)$/iu', pathinfo($bestand, PATHINFO_FILENAME), $titelOvereenkomst);
        $werkTitel = muziektitel((string) ($titelOvereenkomst[1] ?? ''));
        $werkTitel = trim($werkTitel, " \t\n\r\0\x0B-_");
    }
    return [
        'instrument_volgorde' => isPartituur($bestand) ? 0 : $instrumentVolgorde,
        'partij_nummer' => $partijNummer,
        'werk' => $werkIdentiteit,
        'werk_titel' => $werkTitel,
        'partituur' => isPartituur($bestand),
    ];
}

function leesPartijen(string $map, array $instrumenten = []): array
{
    if (!is_dir($map)) {
        return [];
    }

    $partijen = [];
    foreach (scandir($map) as $bestand) {
        if ($bestand === '.' || $bestand === '..' || !is_file($map . DIRECTORY_SEPARATOR . $bestand)) {
            continue;
        }
        if (strtolower(pathinfo($bestand, PATHINFO_EXTENSION)) !== 'pdf' || stripos($bestand, 'MOZ flyer') !== false) {
            continue;
        }
        $partijen[] = [
            'bestand' => $bestand,
            'label' => partijLabel($bestand),
            'strijker' => isStrijkerPartij($bestand),
            'partituur' => isPartituur($bestand),
            'sortering' => partijSorteerGegevens($bestand, $instrumenten),
        ];
    }

    // Een partituur met hetzelfde KV-nummer krijgt de instrumentvolgorde van een partij
    // en partijnummer -1, zodat deze bij de automatische sortering daarvoor komt.
    foreach ($partijen as &$partituur) {
        if (!$partituur['partituur']) {
            continue;
        }
        foreach ($partijen as $partij) {
            if ($partituur['sortering']['werk'] !== '' && $partituur['sortering']['werk'] === $partij['sortering']['werk'] && !$partij['partituur']) {
                $partituur['sortering']['instrument_volgorde'] = $partij['sortering']['instrument_volgorde'];
                $partituur['sortering']['partij_nummer'] = -1;
                break;
            }
        }
    }
    unset($partituur);

    $partijen = sorteerPartijenOpBestandsnaam($partijen);
    return $partijen;
}

function sorteerPartijenOpBestandsnaam(array $partijen): array
{
    usort($partijen, static function (array $eerste, array $tweede): int {
        $eersteNaam = strtolower($eerste['bestand']);
        $tweedeNaam = strtolower($tweede['bestand']);
        $eerstePrefix = substr($eersteNaam, 0, 10);
        $tweedePrefix = substr($tweedeNaam, 0, 10);

        // Alleen bij gelijke eerste tien tekens wordt binnen de bestandsnaamgroep
        // eerst op instrument en partijnummer gesorteerd; anders op de volledige naam.
        if ($eerstePrefix === $tweedePrefix) {
            return [
                $eerste['sortering']['instrument_volgorde'],
                $eerste['sortering']['partij_nummer'],
                $eersteNaam,
            ] <=> [
                $tweede['sortering']['instrument_volgorde'],
                $tweede['sortering']['partij_nummer'],
                $tweedeNaam,
            ];
        }

        $vergelijking = strcasecmp($eersteNaam, $tweedeNaam);
        return $vergelijking !== 0
            ? $vergelijking
            : strcmp($eersteNaam, $tweedeNaam);
    });
    return $partijen;
}

function maakAlfabetischePartijConfiguratie(array $partijen, array $bestaandeConfiguratie): array
{
    $alfabetischePartijen = sorteerPartijenOpBestandsnaam($partijen);
    $configuratie = [];
    foreach ($alfabetischePartijen as $index => $partij) {
        $bestaand = $bestaandeConfiguratie[$partij['bestand']] ?? [];
        $configuratie[$partij['bestand']] = [
            'label' => zonderPdfExtensie((string) ($bestaand['label'] ?? $partij['label'])),
            'volgorde' => $index + 1,
            'betekend' => !empty($bestaand['betekend']) || (!isset($bestaandeConfiguratie[$partij['bestand']]) && preg_match('/betekend/i', $partij['bestand'])),
        ];
    }
    return $configuratie;
}

function partijenPerWerk(array $partijen): array
{
    $groepen = [];
    foreach ($partijen as $partij) {
        $werk = $partij['sortering']['werk'] ?: 'overig';
        $groepen[$werk][] = $partij;
    }
    return $groepen;
}

function sorteerPartijenVolgensConfiguratie(array $partijen, array $configuratie): array
{
    $heeftVolgorde = false;
    foreach ($partijen as $partij) {
        if ((int) ($configuratie[$partij['bestand']]['volgorde'] ?? 0) > 0) {
            $heeftVolgorde = true;
            break;
        }
    }
    if (!$heeftVolgorde) {
        return sorteerPartijenOpBestandsnaam($partijen);
    }

    // Een opgeslagen volgnummer gaat voor de automatische sortering. Bestanden zonder
    // volgnummer komen daarna; bij gelijke nummers bepalen instrument en partij de volgorde.
    usort($partijen, static function (array $eerste, array $tweede) use ($configuratie): int {
        $eersteVolgorde = (int) ($configuratie[$eerste['bestand']]['volgorde'] ?? 0);
        $tweedeVolgorde = (int) ($configuratie[$tweede['bestand']]['volgorde'] ?? 0);
        if ($eersteVolgorde !== 0 || $tweedeVolgorde !== 0) {
            return [
                $eersteVolgorde === 0 ? PHP_INT_MAX : $eersteVolgorde,
                $eerste['sortering']['instrument_volgorde'],
                $eerste['sortering']['partij_nummer'],
                $eerste['bestand'],
            ] <=> [
                $tweedeVolgorde === 0 ? PHP_INT_MAX : $tweedeVolgorde,
                $tweede['sortering']['instrument_volgorde'],
                $tweede['sortering']['partij_nummer'],
                $tweede['bestand'],
            ];
        }
        return [
            $eerste['sortering']['instrument_volgorde'],
            $eerste['sortering']['partij_nummer'],
            $eerste['label'],
        ] <=> [
            $tweede['sortering']['instrument_volgorde'],
            $tweede['sortering']['partij_nummer'],
            $tweede['label'],
        ];
    });
    return $partijen;
}

function html(string $waarde): string
{
    return htmlspecialchars($waarde, ENT_QUOTES, 'UTF-8');
}

function vindFlyerBestand(string $map, array $extensies): ?string
{
    if (!file_exists($map)) {
        return null;
    }
    $bestanden = scandir($map);
    if ($bestanden === false) {
        throw new RuntimeException('De datummap kon niet worden gelezen.');
    }

    foreach ($bestanden as $bestand) {
        if (stripos($bestand, 'MOZ flyer') !== false
            && in_array(strtolower(pathinfo($bestand, PATHINFO_EXTENSION)), $extensies, true)
            && is_file($map . DIRECTORY_SEPARATOR . $bestand)) {
            return $bestand;
        }
    }
    return null;
}

function vindFlyer(string $map): ?string
{
    return vindFlyerBestand($map, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif']);
}

function slaFlyerJpgOp(string $map, string $pdfNaam, string $pdfHash, string $uploadPad): string
{
    $pdf = vindFlyerBestand($map, ['pdf']);
    if ($pdf === null || $pdf !== $pdfNaam) {
        throw new RuntimeException('De PDF-flyer is gewijzigd. Vernieuw de pagina.');
    }
    $huidigeHash = hash_file('sha256', $map . DIRECTORY_SEPARATOR . $pdf);
    if ($huidigeHash === false || !hash_equals($huidigeHash, $pdfHash)) {
        throw new RuntimeException('De PDF-flyer is gewijzigd of kon niet worden gelezen. Vernieuw de pagina.');
    }
    $bestaandeFlyer = vindFlyer($map);
    if ($bestaandeFlyer !== null) {
        return $bestaandeFlyer;
    }
    $grootte = filesize($uploadPad);
    $afbeelding = @getimagesize($uploadPad);
    if ($grootte === false || $grootte < 1 || $grootte > 10000000 || $afbeelding === false
        || $afbeelding[2] !== IMAGETYPE_JPEG || $afbeelding[0] > 4096 || $afbeelding[1] > 4096) {
        throw new RuntimeException('De omgezette flyer is geen geldige JPG of is te groot.');
    }
    $naam = pathinfo($pdf, PATHINFO_FILENAME) . '.jpg';
    $doelpad = $map . DIRECTORY_SEPARATOR . $naam;
    $bron = @fopen($uploadPad, 'rb');
    if ($bron === false) {
        throw new RuntimeException('De omgezette flyer kon niet worden gelezen.');
    }
    try {
        $doel = @fopen($doelpad, 'xb');
        if ($doel === false) {
            $bestaandeFlyer = vindFlyer($map);
            if ($bestaandeFlyer !== null) {
                return $bestaandeFlyer;
            }
            throw new RuntimeException('De JPG-flyer kon niet worden aangemaakt.');
        }
        $geschreven = false;
        try {
            $bytes = stream_copy_to_stream($bron, $doel);
            $geschreven = $bytes !== false && $bytes === $grootte && fflush($doel);
        } finally {
            fclose($doel);
            if (!$geschreven && !unlink($doelpad)) {
                error_log('Flyerconversie: onvolledige JPG kon niet worden verwijderd: ' . $doelpad);
            }
        }
        if (!$geschreven) {
            throw new RuntimeException('De JPG-flyer kon niet volledig worden opgeslagen.');
        }
    } finally {
        fclose($bron);
    }
    return $naam;
}

function maakToelichtingHtml(string $map, string $toelichting, string $titel): string
{
    $flyer = vindFlyer($map);
    if ($flyer === null) {
        return $toelichting === '' ? '' : "        <div>\n" . $toelichting . "\n        </div>\n";
    }

    return "        <div style=\"display:flow-root\">\n"
        . '            <img class="activiteit-flyer" src="' . html(rawurlencode($flyer)) . '" alt="' . html('Flyer voor ' . $titel)
        . "\">\n"
        . ($toelichting === '' ? '' : $toelichting . "\n")
        . "        </div>\n";
}

function leesPaginaConfiguratie(string $map): array
{
    // De configuratie staat verborgen naast de PDF's en de gegenereerde index.php,
    // in de map met de datum van de activiteit.
    $bestand = $map . '/.mozart-webpagina.json';
    if (!is_file($bestand)) {
        return [];
    }

    $inhoud = json_decode((string) file_get_contents($bestand), true);
    return is_array($inhoud) ? $inhoud : [];
}

function bewaarPaginaConfiguratie(string $map, array $configuratie): bool
{
    $inhoud = json_encode($configuratie, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $inhoud !== false && file_put_contents($map . '/.mozart-webpagina.json', $inhoud . PHP_EOL) !== false;
}

$paginaConfiguratie = [];
$gekozenActiviteit = null;
foreach ($activiteiten as $activiteit) {
    if ((int) $activiteit['id'] === $activiteitId) {
        $gekozenActiviteit = $activiteit;
        $paginaConfiguratie = leesPaginaConfiguratie(dirname(__DIR__) . '/' . $activiteit['datum']);
        break;
    }
}

$flyer = null;
$flyerPdf = null;
$flyerFout = '';
if ($gekozenActiviteit !== null) {
    try {
        $flyerMap = dirname(__DIR__) . '/' . $gekozenActiviteit['datum'];
        $flyer = vindFlyer($flyerMap);
        $flyerPdf = $flyer === null ? vindFlyerBestand($flyerMap, ['pdf']) : null;
    } catch (RuntimeException $e) {
        error_log('Flyerdetectie: ' . $e->getMessage());
        $flyerFout = $e->getMessage();
    }
}

if (($_POST['actie'] ?? '') === 'flyer_opslaan') {
    csrfValiderenOfAfwijzen();
    header('Content-Type: application/json; charset=UTF-8');
    try {
        $pdfNaam = $_POST['pdf_naam'] ?? null;
        $pdfHash = $_POST['pdf_hash'] ?? null;
        $upload = $_FILES['flyer_jpg'] ?? null;
        if ($gekozenActiviteit === null || $flyerFout !== '' || !is_string($pdfNaam) || !is_string($pdfHash)
            || !is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
            throw new RuntimeException('De omgezette flyer kon niet worden ontvangen. Vernieuw de pagina en probeer opnieuw.');
        }
        $opgeslagenFlyer = slaFlyerJpgOp($flyerMap, $pdfNaam, $pdfHash, $upload['tmp_name']);
        echo json_encode(['flyer' => $opgeslagenFlyer], JSON_THROW_ON_ERROR);
    } catch (RuntimeException $e) {
        error_log('Flyerconversie: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['fout' => $e->getMessage()], JSON_THROW_ON_ERROR);
    }
    exit;
}

$pdfHash = null;
$csrfToken = '';
if ($flyerPdf !== null) {
    $pdfHash = hash_file('sha256', $flyerMap . DIRECTORY_SEPARATOR . $flyerPdf);
    if ($pdfHash === false) {
        $flyerFout = 'De PDF-flyer kon niet worden gelezen.';
    } else {
        $csrfToken = csrfTokenOphalen();
    }
}

if (isset($_POST['actie']) && in_array($_POST['actie'], ['opslaan', 'herbouw_partijen', 'verwijder_partijen', 'reset_versie', 'genereer'], true)) {
    $genereerPagina = $_POST['actie'] === 'genereer';
    $herbouwPartijen = $_POST['actie'] === 'herbouw_partijen';
    $verwijderPartijen = $_POST['actie'] === 'verwijder_partijen';
    $resetVersie = $_POST['actie'] === 'reset_versie';
    $activiteitId = (int) ($_POST['activiteit_id'] ?? 0);
    $toelichting = trim($_POST['toelichting'] ?? '');
    $solisten = trim($_POST['solisten'] ?? '');
    $toonDeelnemers = isset($_POST['toon_deelnemers']);

    $stmt = $pdo->prepare('SELECT * FROM activiteiten WHERE id = ?');
    $stmt->execute([$activiteitId]);
    $activiteit = $stmt->fetch(PDO::FETCH_ASSOC);
    $gewensteBezetting = $activiteit ? ontleedGewensteBezetting((string) ($activiteit['gewenste_bezetting'] ?? '')) : [];

    if (!$activiteit) {
        $melding = 'Activiteit niet gevonden.';
    } elseif ($genereerPagina && ($flyerFout !== '' || $flyerPdf !== null)) {
        $melding = 'De pagina is niet gegenereerd: de PDF-flyer is nog niet omgezet naar JPG.';
    } elseif ($genereerPagina && $gewensteBezetting === null) {
        $melding = 'De gewenste bezetting heeft niet het formaat 0201-0200[-timp]-66442.';
    } else {
        $datum = $activiteit['datum'];
        $map = dirname(__DIR__) . '/' . $datum;
        if (!is_dir($map) && !mkdir($map, 0755, true)) {
            $melding = 'De datummap kon niet worden aangemaakt.';
        } else {
            $partijen = leesPartijen($map, $instrumenten);
            $verwijderd = 0;
            $verwijderdePartijen = array_values(array_unique(array_map('basename', $paginaConfiguratie['verwijderde_partijen'] ?? [])));
            if ($herbouwPartijen) {
                $verwijderdePartijen = [];
            }
            if ($verwijderPartijen) {
                $beschikbareBestanden = array_flip(array_column($partijen, 'bestand'));
                foreach (array_map('basename', $_POST['verwijder'] ?? []) as $bestand) {
                    $pad = $map . DIRECTORY_SEPARATOR . $bestand;
                    if (isset($beschikbareBestanden[$bestand]) && is_file($pad) && unlink($pad)) {
                        $verwijderd++;
                        $verwijderdePartijen[] = $bestand;
                    }
                }
                $verwijderdePartijen = array_values(array_unique($verwijderdePartijen));
                $partijen = leesPartijen($map, $instrumenten);
            }
            $partijen = array_values(array_filter(
                $partijen,
                static fn (array $partij): bool => !in_array($partij['bestand'], $verwijderdePartijen, true)
            ));
            // De bestandsnaam is de sleutel: de JSON bewaart per bestaande PDF het
            // aangepaste label, volgnummer en de markering 'betekend', niet de PDF zelf.
            $partijConfiguratie = $paginaConfiguratie['partijen'] ?? [];
            $beschikbareBestanden = array_flip(array_column($partijen, 'bestand'));
            foreach ($_POST['partijen'] ?? [] as $partij) {
                $bestand = basename((string) ($partij['bestand'] ?? ''));
                if (!isset($beschikbareBestanden[$bestand])) {
                    continue;
                }
                $partijConfiguratie[$bestand] = [
                    'label' => zonderPdfExtensie((string) ($partij['label'] ?? '')),
                    'volgorde' => max(0, (int) ($partij['volgorde'] ?? 0)),
                    'betekend' => isset($partij['betekend']),
                ];
            }
            $partijConfiguratie = array_intersect_key($partijConfiguratie, array_flip(array_column($partijen, 'bestand')));
            if ($herbouwPartijen) {
                // Herbouwen vervangt de handmatige volgnummers door de automatische
                // bestandsnaamsortering, maar behoudt bestaande labels en markeringen.
                $partijConfiguratie = maakAlfabetischePartijConfiguratie($partijen, $partijConfiguratie);
            }
            $partijen = sorteerPartijenVolgensConfiguratie($partijen, $partijConfiguratie);
            $versie = $resetVersie ? 1 : max(0, (int) ($paginaConfiguratie['versie'] ?? 0)) + ($genereerPagina ? 1 : 0);
            $paginaConfiguratie = [
                'versie' => $versie,
                'toelichting' => $toelichting,
                'solisten' => $solisten,
                'toon_deelnemers' => $toonDeelnemers,
                'partijen' => $partijConfiguratie,
                'verwijderde_partijen' => $verwijderdePartijen,
            ];
            if (!bewaarPaginaConfiguratie($map, $paginaConfiguratie)) {
                $melding = 'De pagina-inhoud kon niet worden opgeslagen.';
            } elseif ($verwijderPartijen) {
                $melding = $verwijderd === 0 ? 'Geen partijen verwijderd.' : $verwijderd . ' partij(en) verwijderd.';
            } elseif ($herbouwPartijen) {
                $melding = 'Partijenindeling opnieuw opgebouwd.';
            } elseif ($resetVersie) {
                $melding = 'Het versienummer is teruggezet naar 1.';
            } elseif (!$genereerPagina) {
                $melding = 'Pagina-inhoud opgeslagen.';
            } else {
            $partijenHtml = '';
            // Groepering volgt de eerste voorkomens in de gesorteerde lijst; binnen
            // ieder werk verschijnen partituren apart en vóór de overige partijen.
            foreach (partijenPerWerk($partijen) as $kvNummer => $werkPartijen) {
                $partiturenHtml = '';
                $werkPartijenHtml = '';
                foreach ($werkPartijen as $partij) {
                    $instellingen = $partijConfiguratie[$partij['bestand']] ?? [];
                    $label = zonderPdfExtensie(($instellingen['label'] ?? '') ?: $partij['label']);
                    $link = rawurlencode($partij['bestand']);
                    if ($partij['strijker'] && !empty($instellingen['betekend'])) {
                        $label .= ' (betekend)';
                    }
                    $item = '            <li><a href="' . html($link) . '" target="_blank">' . html($label) . "</a></li>\n";
                    if ($partij['partituur']) {
                        $partiturenHtml .= $item;
                    } else {
                        $werkPartijenHtml .= $item;
                    }
                }
                $titel = '';
                foreach ($werkPartijen as $partij) {
                    $werkTitel = trim((string) ($partij['sortering']['werk_titel'] ?? ''));
                    if ($werkTitel !== '') {
                        $titel = $werkTitel;
                        break;
                    }
                }
                if ($titel === '') {
                    $titel = $kvNummer === 'overig' ? 'Partituur' : 'Partituur KV ' . $kvNummer;
                }
                $partijenHtml .= '        <h4>' . html($titel) . "</h4>\n";
                $partijenHtml .= $partiturenHtml === '' ? "        <p>Nog niet beschikbaar.</p>\n" : "        <ul>\n" . $partiturenHtml . "        </ul>\n";
                $partijenHtml .= $werkPartijenHtml === '' ? "        <p>[partijen nog niet beschikbaar]</p>\n" : "        <ul class=\"partijen-kolommen\">\n" . $werkPartijenHtml . "        </ul>\n";
            }
            if ($partijenHtml === '') {
                $partijenHtml = "        <p>Er zijn nog geen PDF-partijen in deze map.</p>\n";
            }

            $titel = $activiteit['omschrijving'] ?: 'Mozart op Zaterdag';
            $gegenereerdOp = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('d-m-Y H:i');
            $omschrijvingHtml = maakToelichtingHtml($map, $toelichting, $titel);
            $solistenHtml = $solisten === '' ? '' : "        <h2>De solisten</h2>\n        <div>\n" . $solisten . "\n        </div>\n";
            $bezettingHtml = "        <h2>Bezetting</h2>\n";
            if ($toonDeelnemers) {
                $bezettingHtml .= str_replace(
                    '__ACTIVITEIT_ID__',
                    (string) $activiteitId,
                    <<<'PHP'
        <?php
        require_once '../connections/MozartopZaterdag.php';
        require_once '../includes/bezetting.inc.php';
        $stmt = $pdo->prepare('SELECT gewenste_bezetting FROM activiteiten WHERE id = ?');
        $stmt->execute([__ACTIVITEIT_ID__]);
        $notatie = $stmt->fetchColumn();
        if ($notatie === false) {
            throw new RuntimeException('Activiteit niet gevonden.');
        }
        $gewensteBezetting = ontleedGewensteBezetting((string) $notatie);
        if ($gewensteBezetting === null) {
            throw new RuntimeException('De gewenste bezetting heeft niet het formaat 0201-0200[-timp]-66442.');
        }
        $stmt = $pdo->prepare("SELECT d.voornaam, d.achternaam, ad.partij, i.naam AS instrument
             FROM activiteit_deelnemers ad
             JOIN deelnemers d ON d.id = ad.deelnemer_id
             LEFT JOIN instrumenten i ON i.id = ad.instrument_id
             WHERE ad.activiteit_id = ? AND ad.status <> 'nee' AND ad.toegelaten = 1
             ORDER BY CASE WHEN i.id IS NULL THEN 1 ELSE 0 END,
                 CASE WHEN LOWER(TRIM(i.naam)) = 'pauken' THEN COALESCE((SELECT MIN(i2.id) FROM instrumenten i2 WHERE LOWER(TRIM(i2.naam)) LIKE 'trompet%'), i.id) ELSE i.id END,
                 CASE WHEN LOWER(TRIM(i.naam)) = 'pauken' THEN 1 ELSE 0 END,
                 CASE WHEN LOWER(TRIM(i.naam)) = 'viool' AND LOWER(COALESCE(ad.partij, '')) REGEXP '2' THEN 2 WHEN LOWER(TRIM(i.naam)) = 'viool' THEN 1 ELSE 0 END,
                 CASE WHEN LOWER(COALESCE(ad.partij, '')) REGEXP 'concertmeester|aanvoerder' THEN 0 ELSE 1 END,
                 CASE WHEN TRIM(COALESCE(ad.partij, '')) = '' THEN 1 ELSE 0 END,
                 ad.partij, d.achternaam, d.voornaam");
        $stmt->execute([__ACTIVITEIT_ID__]);
        $deelnemers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $deelnemersRijen = maakBezettingsRijen($deelnemers, [], $gewensteBezetting);
        ?>
        <p>Er zijn <?= count($deelnemers) ?> toegelaten deelnemers.</p>
        <table class="w3-table w3-striped w3-bordered" id="deelnemers">
            <thead><tr><th>voornaam</th><th>achternaam</th><th>instrument</th></tr></thead>
            <tbody>
                <?php if ($deelnemersRijen === []): ?>
                    <tr><td colspan="3">Er zijn nog geen deelnemers toegelaten.</td></tr>
                <?php else: ?>
                    <?php foreach ($deelnemersRijen as $rij): ?>
                        <tr>
                            <?php if ($rij['vacature']): ?>
                                <td><em class="w3-text-red">Vacature</em></td>
                                <td></td>
                                <td><?= htmlspecialchars($rij['stemgroep'], ENT_QUOTES, 'UTF-8') ?></td>
                            <?php else: ?>
                                <?php $deelnemer = $rij['speler']; ?>
                                <td><?= htmlspecialchars((string) $deelnemer['voornaam'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $deelnemer['achternaam'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars(trim(($deelnemer['instrument'] ?? '') . ' ' . ($deelnemer['partij'] ?? '')), ENT_QUOTES, 'UTF-8') ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
PHP
                );
            } else {
                $bezettingHtml .= "        <p>Hier wordt binnenkort de bezetting getoond</p>\n";
            }
            $gegenereerd = '<?php require_once __DIR__ . \'/../includes/inloggen.php\'; ?>' . "\n";
            $gegenereerd .= '<!DOCTYPE html>' . "\n<html lang=\"nl\">\n<head>\n";
            $gegenereerd .= '    <meta charset="UTF-8">' . "\n";
            $gegenereerd .= '    <meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
            $gegenereerd .= '    <title>' . html($titel) . "</title>\n    <link href=\"/css/moz.css\" rel=\"stylesheet\" type=\"text/css\">\n";
            $gegenereerd .= "    <style>\n        .partijen-kolommen { column-count: 2; }\n        .activiteit-flyer { float: left; width: 350px; max-width: calc(100% - 25px); height: auto; margin: 0 25px 20px 0; }\n        @media (max-width: 600px) { .partijen-kolommen { column-count: 1; } }\n        @media (max-width: 600px) { .activiteit-flyer { float: none; display: block; width: 100%; max-width: 100%; } }\n    </style>\n</head>\n<body>\n";
            $gegenereerd .= "    <div class=\"w3-content w3-white w3-panel\" style=\"padding-bottom: 3em;\">\n";
            $gegenereerd .= "        <?php require_once '../navigatie.htm'; ?>\n";
            $gegenereerd .= '        <h3>Mozart op Zaterdag op ' . nederlandseDatum($datum) . ":</h3>\n";
            $gegenereerd .= '        <h1>' . html($titel) . "</h1>\n";
            $gegenereerd .= '        <p><small>Versie ' . $versie . ', gegenereerd op ' . $gegenereerdOp . "</small></p>\n";
            $gegenereerd .= $omschrijvingHtml;
            $gegenereerd .= $solistenHtml;
            $gegenereerd .= "        <h3>Partijen</h3>\n" . $partijenHtml;
            $gegenereerd .= $bezettingHtml;
            $gegenereerd .= "    </div>\n</body>\n</html>\n";

            if (file_put_contents($map . '/index.php', $gegenereerd) === false) {
                $melding = 'De webpagina kon niet worden geschreven.';
            } else {
                $voorbeeldPartijen = $partijen;
                $melding = 'Webpagina gegenereerd in ' . $datum . '/index.php.';
            }
            }
        }
    }
}

if (isset($_POST['actie']) && $_POST['actie'] === 'laad_json') {
    $activiteitId = (int) ($_POST['activiteit_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT datum FROM activiteiten WHERE id = ?');
    $stmt->execute([$activiteitId]);
    $activiteit = $stmt->fetch(PDO::FETCH_ASSOC);
    $uploadFout = $_FILES['pagina_json']['error'] ?? UPLOAD_ERR_NO_FILE;

    if (!$activiteit) {
        $melding = 'Activiteit niet gevonden.';
    } elseif ($uploadFout !== UPLOAD_ERR_OK) {
        $melding = 'Selecteer een geldig JSON-bestand.';
    } elseif (strtolower(pathinfo($_FILES['pagina_json']['name'] ?? '', PATHINFO_EXTENSION)) !== 'json') {
        $melding = 'Alleen JSON-bestanden kunnen worden geladen.';
    } else {
        $configuratie = json_decode((string) file_get_contents($_FILES['pagina_json']['tmp_name']), true);
        if (!is_array($configuratie)) {
            $melding = 'Het geselecteerde bestand bevat geen geldige JSON.';
        } else {
            $map = dirname(__DIR__) . '/' . $activiteit['datum'];
            if (!is_dir($map) && !mkdir($map, 0755, true)) {
                $melding = 'De datummap kon niet worden aangemaakt.';
            } elseif (!bewaarPaginaConfiguratie($map, $configuratie)) {
                $melding = 'De JSON-inhoud kon niet worden opgeslagen.';
            } else {
                $paginaConfiguratie = $configuratie;
                $melding = 'Opgeslagen pagina-inhoud geladen. Je kunt deze nu verder bewerken.';
            }
        }
    }
}

if ($gekozenActiviteit !== null && $voorbeeldPartijen === []) {
    $voorbeeldPartijen = leesPartijen(dirname(__DIR__) . '/' . $gekozenActiviteit['datum'], $instrumenten);
    $voorbeeldPartijen = array_values(array_filter(
        $voorbeeldPartijen,
        static fn (array $partij): bool => !in_array($partij['bestand'], $paginaConfiguratie['verwijderde_partijen'] ?? [], true)
    ));
    $voorbeeldPartijen = sorteerPartijenVolgensConfiguratie($voorbeeldPartijen, $paginaConfiguratie['partijen'] ?? []);
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <title>Genereer webpagina's</title>
    <link href="/css/moz.css" rel="stylesheet" type="text/css">
    <style>
        .partijen-lijst { list-style: none; margin: 0; padding: 0; }
        .partij-item { display: flex; align-items: center; flex-wrap: wrap; gap: .6em; padding: .5em; border-bottom: 1px solid #ddd; }
        .partij-item.slepen { opacity: .5; }
        .partij-greep { cursor: grab; font-size: 1.3em; line-height: 1; padding: .2em .4em; }
    </style>
    <script src="https://cdn.ckeditor.com/4.22.1/full-all/ckeditor.js"></script>
    <?php if ($flyerPdf !== null && $flyerFout === ''): ?>
        <script defer src="flyer-conversie.js"></script>
    <?php endif; ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (window.CKEDITOR) {
                document.querySelectorAll('.rijke-editor').forEach(function (editor) {
                    CKEDITOR.replace(editor.id, {
                        height: editor.id === 'toelichting' ? 320 : 240,
                        language: 'nl',
                        versionCheck: false,
                        extraPlugins: 'autogrow,autolink,codesnippet,emoji,placeholder,tableresize,uicolor',
                        removePlugins: 'a11ychecker,ckfinder,cloudservices,easyimage,exportpdf',
                        toolbarGroups: [
                            { name: 'document', groups: ['mode', 'document', 'doctools'] },
                            { name: 'clipboard', groups: ['clipboard', 'undo'] },
                            { name: 'editing', groups: ['find', 'selection', 'spellchecker'] },
                            { name: 'forms' },
                            '/',
                            { name: 'basicstyles', groups: ['basicstyles', 'cleanup'] },
                            { name: 'paragraph', groups: ['list', 'indent', 'blocks', 'align', 'bidi'] },
                            { name: 'links' },
                            { name: 'insert' },
                            '/',
                            { name: 'styles' },
                            { name: 'colors' },
                            { name: 'tools' },
                            { name: 'others' },
                            { name: 'about' }
                        ]
                    });
                });
            }

            document.querySelectorAll('.partijen-lijst').forEach(function (lijst) {
                var gesleeptItem = null;
                // Leg de huidige zichtbare sleepvolgorde vast in de verborgen velden
                // voordat het formulier de partijconfiguratie naar de server stuurt.
                var werkVolgordeBij = function () {
                    lijst.querySelectorAll('.partij-item').forEach(function (rij, index) {
                        var volgorde = rij.querySelector('[name$="[volgorde]"]');
                        if (volgorde) {
                            volgorde.value = index + 1;
                        }
                    });
                };
                lijst.querySelectorAll('.partij-item').forEach(function (item) {
                    item.addEventListener('dragstart', function () {
                        gesleeptItem = item;
                        item.classList.add('slepen');
                    });
                    item.addEventListener('dragend', function () {
                        item.classList.remove('slepen');
                        gesleeptItem = null;
                        werkVolgordeBij();
                    });
                    item.addEventListener('dragover', function (event) {
                        event.preventDefault();
                        if (gesleeptItem && gesleeptItem !== item) {
                            var midden = item.getBoundingClientRect().top + item.getBoundingClientRect().height / 2;
                            lijst.insertBefore(gesleeptItem, event.clientY < midden ? item : item.nextSibling);
                            werkVolgordeBij();
                        }
                    });
                });
                lijst.closest('form').addEventListener('submit', werkVolgordeBij);
            });
        });

        // Onthoud de scrollpositie zodat je na een actie terugkomt waar je bezig was.
        (function () {
            var scrollSleutel = 'onderhoud-scroll-' + window.location.pathname;
            var opgeslagenPositie = sessionStorage.getItem(scrollSleutel);
            if (opgeslagenPositie !== null) {
                sessionStorage.removeItem(scrollSleutel);
                requestAnimationFrame(function () {
                    var positie = JSON.parse(opgeslagenPositie);
                    window.scrollTo(0, positie.windowY || 0);
                    var tabelScroll = document.querySelector('.tabel-scroll');
                    if (tabelScroll) {
                        tabelScroll.scrollTop = positie.tabelY || 0;
                        tabelScroll.scrollLeft = positie.tabelX || 0;
                    }
                });
            }
            var bewaarScrollPositie = function () {
                var tabelScroll = document.querySelector('.tabel-scroll');
                sessionStorage.setItem(scrollSleutel, JSON.stringify({
                    windowY: window.scrollY,
                    tabelY: tabelScroll ? tabelScroll.scrollTop : 0,
                    tabelX: tabelScroll ? tabelScroll.scrollLeft : 0
                }));
            };
            document.querySelectorAll('form').forEach(function (form) {
                form.addEventListener('submit', bewaarScrollPositie);
            });
        })();
    </script>
</head>
<body>
    <div class="w3-content w3-mobile w3-white w3-panel" style="max-width:1100px; padding-bottom:3em;">
        <h3>Genereer webpagina's</h3>
        <?php if ($melding !== ''): ?>
            <p class="w3-panel w3-pale-green w3-leftbar w3-border-green"><?= html($melding) ?></p>
        <?php endif; ?>

        <form method="get">
            <p>
                <label for="activiteit_id">Activiteit</label>
                <select class="w3-select" id="activiteit_id" name="activiteit_id" onchange="this.form.submit()" required>
                    <?php foreach ($activiteiten as $activiteit): ?>
                        <option value="<?= (int) $activiteit['id'] ?>" <?= (int) $activiteit['id'] === $activiteitId ? 'selected' : '' ?>>
                            <?= html(date('d-m-Y', strtotime($activiteit['datum'])) . ' - ' . $activiteit['plaats']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>
        </form>

        <form method="post">
            <input type="hidden" name="activiteit_id" value="<?= $activiteitId ?>">
            <?php if ($gekozenActiviteit !== null): ?>
                <h4><strong><?= html($gekozenActiviteit['omschrijving'] ?: 'Mozart op Zaterdag') ?></strong></h4>
                <p class="flyer-status" id="flyer-status" <?php if ($flyerPdf !== null && $flyerFout === ''): ?>data-pdf-url="../<?= rawurlencode($gekozenActiviteit['datum']) ?>/<?= rawurlencode($flyerPdf) ?>" data-pdf-naam="<?= html($flyerPdf) ?>" data-pdf-hash="<?= html($pdfHash) ?>" data-activiteit-id="<?= (int) $activiteitId ?>" data-csrf-token="<?= html($csrfToken) ?>"<?php endif; ?>><?php if ($flyerFout !== ''): ?><?= html($flyerFout) ?><?php elseif ($flyer !== null): ?>Flyer gevonden: <?= html($flyer) ?><?php elseif ($flyerPdf !== null): ?>PDF-flyer gevonden: <?= html($flyerPdf) ?>. Bezig met omzetten; hiervoor is JavaScript nodig.<?php else: ?>Geen flyer gevonden in de datummap (zoek naar een afbeelding of PDF met "MOZ flyer" in de bestandsnaam).<?php endif; ?></p>
                <?php $gegenereerdePagina = dirname(__DIR__) . '/' . $gekozenActiviteit['datum'] . '/index.php'; ?>
                <?php if (is_file($gegenereerdePagina)): ?>
                    <p><a href="/<?= html($gekozenActiviteit['datum']) ?>/index.php" target="_blank">Open de gegenereerde pagina</a></p>
                <?php endif; ?>
            <?php endif; ?>
            <p>
                <label for="toelichting">Toelichting</label>
                <textarea class="rijke-editor" id="toelichting" name="toelichting" rows="8" placeholder="Schrijf hier de toelichting voor de webpagina..."><?= html((string) ($paginaConfiguratie['toelichting'] ?? '')) ?></textarea>
            </p>
            <p>
                <label for="solisten">Solist(en), facultatief</label>
                <textarea class="rijke-editor" id="solisten" name="solisten" rows="5" placeholder="Bijvoorbeeld: &lt;h4&gt;Naam (instrument)&lt;/h4&gt;&lt;p&gt;Biografie...&lt;/p&gt;"><?= html((string) ($paginaConfiguratie['solisten'] ?? '')) ?></textarea>
            </p>
            <h4>Partijen in de datummap</h4>
            <?php if ($voorbeeldPartijen === []): ?>
                <p>Geen PDF-partijen gevonden in de map.</p>
            <?php else: ?>
                <ul class="partijen-lijst">
                    <?php foreach ($voorbeeldPartijen as $index => $partij): ?>
                        <?php if ($partij['partituur']) continue; ?>
                        <?php $instellingen = $paginaConfiguratie['partijen'][$partij['bestand']] ?? []; ?>
                        <li class="partij-item" draggable="true">
                            <span class="partij-greep" title="Sleep om de volgorde te wijzigen" aria-hidden="true">&#9776;</span>
                            <input type="hidden" name="partijen[<?= $index ?>][bestand]" value="<?= html($partij['bestand']) ?>">
                            <label>
                                <input type="checkbox" name="verwijder[]" value="<?= html($partij['bestand']) ?>">
                                Wissen
                            </label>
                            <input type="hidden" name="partijen[<?= $index ?>][volgorde]" value="<?= (int) ($instellingen['volgorde'] ?? (!isset($paginaConfiguratie['partijen']) || $paginaConfiguratie['partijen'] === [] ? $index + 1 : 0)) ?>">
                            <label>
                                Tekst
                                <input class="w3-input" type="text" name="partijen[<?= $index ?>][label]" value="<?= html(zonderPdfExtensie((string) ($instellingen['label'] ?? $partij['label']))) ?>" style="display:inline-block; width:36em;">
                            </label>
                            <?php if ($partij['strijker']): ?>
                                <label>
                                    <input type="checkbox" name="partijen[<?= $index ?>][betekend]" <?= !empty($instellingen['betekend']) || (!isset($paginaConfiguratie['partijen'][$partij['bestand']]) && preg_match('/betekend/i', $partij['bestand'])) ? 'checked' : '' ?>>
                                    betekend
                                </label>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p>De keuzelijst toont alleen activiteiten vanaf vandaag. De bezetting wordt automatisch opgebouwd uit bevestigde deelnemers, inclusief hun toegewezen partij. Bij elk bezoek aan de gegenereerde pagina wordt de actuele gewenste bezetting uit de activiteitentabel gelezen. Ontbrekende spelers worden als rode vacature getoond. Gebruik vijf cijfers voor de gewenste aantallen strijkers (eerste viool, tweede viool, altviool, cello, contrabas); bij 'str' worden geen strijkersvacatures berekend. De volgende generatie wordt versie <?= max(0, (int) ($paginaConfiguratie['versie'] ?? 0)) + 1 ?>.</p>
            <p>
                <label>
                    <input type="checkbox" name="toon_deelnemers" <?= !empty($paginaConfiguratie['toon_deelnemers']) ? 'checked' : '' ?>>
                    Namen van toegelaten deelnemers tonen
                </label>
            </p>
            <button class="w3-button w3-light-grey" type="submit" name="actie" value="opslaan">Opslaan</button>
            <button class="w3-button w3-light-grey" type="submit" name="actie" value="herbouw_partijen">Partijenindeling opnieuw opbouwen</button>
            <button class="w3-button w3-light-grey" type="submit" name="actie" value="reset_versie" onclick="return confirm('Het versienummer wordt teruggezet naar 1. Doorgaan?');">Versienummer terugzetten naar 1</button>
            <button class="w3-button w3-red" type="submit" name="actie" value="verwijder_partijen" onclick="return confirm('De aangevinkte PDF-partijen worden definitief verwijderd. Doorgaan?');">Geselecteerde partijen wissen</button>
            <button class="w3-button w3-blue" type="submit" name="actie" value="genereer" id="genereer-knop" <?= $flyerPdf !== null || $flyerFout !== '' ? 'disabled' : '' ?>>Webpagina genereren</button>
        </form>
    </div>
</body>
</html>
