<?php
ini_set('display_errors', '1');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/inloggen.php';
require_once __DIR__ . '/../connections/MozartopZaterdag.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/mail_tracking.php';
require_once __DIR__ . '/../includes/deelnemers_mail.inc.php';
require_once __DIR__ . '/../includes/csrf.php';

zorgVoorMailTrackingTabel($pdo);

// Beheerpagina's bevatten persoonsgegevens en mogen niet worden gecachet of ingesloten.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

// Accepteer wijzigingen alleen vanuit een formulier met een geldig CSRF-cookietoken.
$csrfToken = csrfTokenOphalen();
csrfValiderenOfAfwijzen();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $toegestaneActies = [
        'mailteksten_opslaan',
        'mailteksten_json_laden',
        'status_opslaan',
        'toelating_intrekken',
        'toelaten',
        'afwijzen',
        'uitnodigen',
        'afwijzen_met_mail',
        'toelaten_met_mail',
        'instrument_niet_nodig_met_mail',
        'vrijgekomen_plaats_bezet_met_mail',
    ];
    if (!in_array($_POST['actie'] ?? '', $toegestaneActies, true)) {
        http_response_code(400);
        exit('Onbekende actie.');
    }
}

$melding = is_string($_SESSION['beschikbaarheid_melding'] ?? null)
    ? $_SESSION['beschikbaarheid_melding']
    : '';
unset($_SESSION['beschikbaarheid_melding']);
$mailtekstenZojuistOpgeslagen = ($_SESSION['beschikbaarheid_mailteksten_opgeslagen'] ?? false) === true;
unset($_SESSION['beschikbaarheid_mailteksten_opgeslagen']);
set_time_limit(15);
$activiteitId = (int) ($_GET['activiteit_id'] ?? $_POST['activiteit_id'] ?? 0);
$toonParameter = $_GET['toon'] ?? null;
$toonModus = in_array($toonParameter, ['toegelaten', 'ja_misschien'], true) ? $toonParameter : 'ja_misschien';
// Toon alleen activiteiten die nog moeten plaatsvinden.
$activiteiten = $pdo->query('SELECT id, datum, plaats, omschrijving FROM activiteiten WHERE datum >= CURDATE() ORDER BY datum')->fetchAll(PDO::FETCH_ASSOC);
if ($activiteitId === 0 && $activiteiten !== []) $activiteitId = (int) $activiteiten[0]['id'];
$instrumenten = $pdo->query("SELECT id, naam FROM instrumenten ORDER BY CASE WHEN LOWER(TRIM(naam)) = 'pauken' THEN COALESCE((SELECT MIN(i2.id) FROM instrumenten i2 WHERE LOWER(TRIM(i2.naam)) LIKE 'trompet%'), id) ELSE id END, CASE WHEN LOWER(TRIM(naam)) = 'pauken' THEN 1 ELSE 0 END, id")->fetchAll(PDO::FETCH_ASSOC);

$standaardOnderwerp = '';
$standaardAfwijzingsOnderwerp = '';
$gmailGebruikersnaam = 'info@mozartopzaterdag.nl';
$gmailGebruikersnaamBestand = __DIR__ . '/../includes/_tst/MOZART_GMAIL_USERNAME.txt';
$gmailAppWachtwoord = '';
$gmailWachtwoordBron = 'niet gevonden';
$gmailBestandBestaat = file_exists($gmailGebruikersnaamBestand);
$gmailBestandLeesbaar = is_readable($gmailGebruikersnaamBestand);
$gmailCredentialRegels = 0;
if ($gmailBestandLeesbaar) {
    $credentialRegels = preg_split('/\r\n|\r|\n/', trim((string) file_get_contents($gmailGebruikersnaamBestand)));
    $gmailCredentialRegels = count(array_filter($credentialRegels, static fn (string $regel): bool => trim($regel) !== ''));
    $ongelabeldeRegels = [];
    foreach ($credentialRegels as $regel) {
        $regel = trim($regel);
        if ($regel === '' || str_starts_with($regel, '#')) {
            continue;
        }
        if (preg_match('/^([^:=]+)\s*[:=]\s*(.*)$/', $regel, $delen)) {
            $naam = strtolower(trim($delen[1]));
            $waarde = trim($delen[2]);
            if (in_array($naam, ['username', 'gebruikersnaam', 'gmail_username', 'mozart_gmail_username'], true)) {
                $gmailGebruikersnaam = $waarde;
            } elseif (in_array($naam, ['password', 'wachtwoord', 'app_password', 'gmail_app_password', 'mozart_gmail_app_password'], true)) {
                $gmailAppWachtwoord = preg_replace('/\s+/', '', $waarde);
                $gmailWachtwoordBron = 'bestand';
            }
        } else {
            $ongelabeldeRegels[] = $regel;
        }
    }
    if ($gmailAppWachtwoord === '' && isset($ongelabeldeRegels[1])) {
        $gmailGebruikersnaam = $ongelabeldeRegels[0];
        $gmailAppWachtwoord = preg_replace('/\s+/', '', $ongelabeldeRegels[1]);
        $gmailWachtwoordBron = 'bestand';
    }
}
$gmailGebruikersnaam = getenv('MOZART_GMAIL_USERNAME') ?: $gmailGebruikersnaam;
$gmailOmgevingsWachtwoord = getenv('MOZART_GMAIL_APP_PASSWORD');
if ($gmailOmgevingsWachtwoord !== false && $gmailOmgevingsWachtwoord !== '') {
    $gmailAppWachtwoord = preg_replace('/\s+/', '', $gmailOmgevingsWachtwoord);
    $gmailWachtwoordBron = 'omgeving';
}
// Mailteksten komen uitsluitend uit JSON/mailteksten.json; er zijn geen ingebouwde standaardteksten meer.
$standaardMail = '';
$standaardAfwijzingsMail = '';
$instrumentNietNodigOnderwerp = 'Mozart op Zaterdag: Instrument niet nodig op {{datum}}';
$instrumentNietNodigMail = '<p>Beste {{voornaam}},</p><p>Voor Mozart op Zaterdag op {{datum}} is {{instrument}} helaas niet nodig. Ik hoop je bij een van de volgende afleveringen of in andere projecten weer te zien.</p><p>Hartelijke groet,</p><p>Dirkjan Horringa</p>';
$vrijgekomenPlaatsBezetOnderwerp = 'Mozart op Zaterdag op {{datum}}: de plaats is alweer bezet';
$vrijgekomenPlaatsBezetMail = '<p>Beste {{voornaam}},</p><p>Bedankt voor je reactie op mijn uitnodiging voor Mozart op Zaterdag op {{datum}}. De vrijgekomen plaats is inmiddels alweer bezet, dus je bent deze keer niet meer nodig. Sorry voor het ongemak; ik hoop je bij een volgende gelegenheid weer te zien.</p><p>Hartelijke groet,</p><p>Dirkjan Horringa</p>';
$toelatingsOnderwerp = $standaardOnderwerp;
$toelatingsMail = $standaardMail;
$mailteksten = [
    'toelaten' => ['onderwerp' => $toelatingsOnderwerp, 'tekst' => $toelatingsMail],
    'uitnodigen' => ['onderwerp' => $standaardOnderwerp, 'tekst' => $standaardMail],
    'afwijzen' => ['onderwerp' => $standaardAfwijzingsOnderwerp, 'tekst' => $standaardAfwijzingsMail],
    'instrument_niet_nodig' => ['onderwerp' => $instrumentNietNodigOnderwerp, 'tekst' => $instrumentNietNodigMail],
    'vrijgekomen_plaats_bezet' => ['onderwerp' => $vrijgekomenPlaatsBezetOnderwerp, 'tekst' => $vrijgekomenPlaatsBezetMail],
];
$mailtekstenMap = __DIR__ . '/../JSON';
// Eén vast bestand voor laden én opslaan; een losse "nieuwste van meerdere bestanden"-selectie kan per ongeluk een stray kopie kiezen.
$mailtekstenBestand = $mailtekstenMap . '/mailteksten.json';
$mailtekstenBestandsnaam = basename($mailtekstenBestand);
// Toon het herleide serverpad, zodat verifieerbaar is dat dit de JSON-map op de server zelf is (niet een lokale kopie).
$mailtekstenVolledigPad = realpath($mailtekstenBestand) ?: $mailtekstenBestand;
// PHP-FPM-workers bewaren stat-/realpath-cache tussen requests; wis die zodat we altijd de actuele bestandsinformatie van de server lezen.
clearstatcache(true, $mailtekstenBestand);
$mailtekstenGewijzigdOp = is_file($mailtekstenBestand)
    ? (new DateTimeImmutable('@' . filemtime($mailtekstenBestand)))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i:s')
    : 'nog niet opgeslagen';
try {
    if (!is_readable($mailtekstenBestand)) {
        throw new RuntimeException('Bestand niet gevonden op de server: ' . $mailtekstenBestand . '.');
    }
    // Lees de inhoud rechtstreeks van schijf; nooit een eerder in dit proces gebufferde versie gebruiken.
    clearstatcache(true, $mailtekstenBestand);
    $geladenMailteksten = json_decode((string) file_get_contents($mailtekstenBestand), true, 16, JSON_THROW_ON_ERROR);
    foreach (['toelaten', 'uitnodigen', 'afwijzen', 'instrument_niet_nodig', 'vrijgekomen_plaats_bezet'] as $mailtype) {
        if (!is_string($geladenMailteksten[$mailtype]['onderwerp'] ?? null) || !is_string($geladenMailteksten[$mailtype]['tekst'] ?? null)) {
            throw new RuntimeException('Mailtekst ' . $mailtype . ' ontbreekt of is ongeldig.');
        }
    }
    $mailteksten = $geladenMailteksten;
    $toelatingsOnderwerp = $mailteksten['toelaten']['onderwerp'];
    $toelatingsMail = $mailteksten['toelaten']['tekst'];
    $standaardOnderwerp = $mailteksten['uitnodigen']['onderwerp'];
    $standaardMail = $mailteksten['uitnodigen']['tekst'];
    $standaardAfwijzingsOnderwerp = $mailteksten['afwijzen']['onderwerp'];
    $standaardAfwijzingsMail = $mailteksten['afwijzen']['tekst'];
    $instrumentNietNodigOnderwerp = $mailteksten['instrument_niet_nodig']['onderwerp'];
    $instrumentNietNodigMail = $mailteksten['instrument_niet_nodig']['tekst'];
    $vrijgekomenPlaatsBezetOnderwerp = $mailteksten['vrijgekomen_plaats_bezet']['onderwerp'];
    $vrijgekomenPlaatsBezetMail = $mailteksten['vrijgekomen_plaats_bezet']['tekst'];
} catch (Throwable $e) {
    $melding = 'De JSON-mailteksten konden niet worden geladen; vul de mailteksten hieronder handmatig in. ' . $e->getMessage();
}

// Toon een net geüploade JSON meteen in de formuliervelden, nog vóór een expliciete opslaan-actie.
if (is_array($_SESSION['beschikbaarheid_mailteksten_geladen'] ?? null)) {
    $mailteksten = $_SESSION['beschikbaarheid_mailteksten_geladen'];
    $toelatingsOnderwerp = $mailteksten['toelaten']['onderwerp'];
    $toelatingsMail = $mailteksten['toelaten']['tekst'];
    $standaardOnderwerp = $mailteksten['uitnodigen']['onderwerp'];
    $standaardMail = $mailteksten['uitnodigen']['tekst'];
    $standaardAfwijzingsOnderwerp = $mailteksten['afwijzen']['onderwerp'];
    $standaardAfwijzingsMail = $mailteksten['afwijzen']['tekst'];
    $instrumentNietNodigOnderwerp = $mailteksten['instrument_niet_nodig']['onderwerp'];
    $instrumentNietNodigMail = $mailteksten['instrument_niet_nodig']['tekst'];
    $vrijgekomenPlaatsBezetOnderwerp = $mailteksten['vrijgekomen_plaats_bezet']['onderwerp'];
    $vrijgekomenPlaatsBezetMail = $mailteksten['vrijgekomen_plaats_bezet']['tekst'];
    unset($_SESSION['beschikbaarheid_mailteksten_geladen']);
}

$mailtekstenOpslaanGelukt = false;
if (($_POST['actie'] ?? '') === 'mailteksten_json_laden') {
    try {
        $upload = $_FILES['mailteksten_json'] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Kies een geldig JSON-bestand om te laden.');
        }
        if ($upload['size'] > 300000) {
            throw new RuntimeException('Het JSON-bestand is te groot.');
        }
        $geuploadeMailteksten = json_decode((string) file_get_contents($upload['tmp_name']), true, 16, JSON_THROW_ON_ERROR);
        $nieuweGeladenMailteksten = [];
        foreach (['toelaten', 'uitnodigen', 'afwijzen', 'instrument_niet_nodig', 'vrijgekomen_plaats_bezet'] as $mailtype) {
            $ingeladenMailtekst = $geuploadeMailteksten[$mailtype] ?? null;
            if (!is_array($ingeladenMailtekst) || !is_string($ingeladenMailtekst['onderwerp'] ?? null) || !is_string($ingeladenMailtekst['tekst'] ?? null)) {
                throw new RuntimeException('Mailtekst ' . $mailtype . ' ontbreekt of is ongeldig in het geüploade bestand.');
            }
            $onderwerp = trim($ingeladenMailtekst['onderwerp']);
            $tekst = trim($ingeladenMailtekst['tekst']);
            if ($onderwerp === '' || $tekst === '') {
                throw new RuntimeException('Onderwerp en tekst zijn verplicht voor ' . $mailtype . '.');
            }
            if (strlen($onderwerp) > 255 || preg_match('/[\r\n]/', $onderwerp)) {
                throw new RuntimeException('Het onderwerp voor ' . $mailtype . ' is te lang of bevat een regeleinde.');
            }
            if (strlen($tekst) > 200000) {
                throw new RuntimeException('De tekst voor ' . $mailtype . ' is te groot.');
            }
            $nieuweGeladenMailteksten[$mailtype] = ['onderwerp' => $onderwerp, 'tekst' => $tekst];
        }
        $_SESSION['beschikbaarheid_mailteksten_geladen'] = $nieuweGeladenMailteksten;
        $melding = 'JSON geladen in de formuliervelden. Controleer de inhoud en klik op "Alle mailteksten opslaan" om te bevestigen.';
    } catch (Throwable $e) {
        $melding = 'JSON niet geladen: ' . $e->getMessage();
    }
}

if (($_POST['actie'] ?? '') === 'mailteksten_opslaan') {
    try {
        $backupBestandsnaam = null;
        $nieuweMailteksten = [];
        $ingediendeMailteksten = $_POST['mailteksten'] ?? null;
        if (!is_array($ingediendeMailteksten)) {
            throw new RuntimeException('De mailteksten ontbreken of hebben een ongeldig formaat.');
        }
        foreach (['toelaten', 'uitnodigen', 'afwijzen', 'instrument_niet_nodig', 'vrijgekomen_plaats_bezet'] as $mailtype) {
            $ingediendeMailtekst = $ingediendeMailteksten[$mailtype] ?? null;
            if (!is_array($ingediendeMailtekst) || !is_string($ingediendeMailtekst['onderwerp'] ?? null) || !is_string($ingediendeMailtekst['tekst'] ?? null)) {
                throw new RuntimeException('Mailtekst ' . $mailtype . ' heeft een ongeldig formaat.');
            }
            $onderwerp = trim($ingediendeMailtekst['onderwerp']);
            $tekst = trim($ingediendeMailtekst['tekst']);
            if ($onderwerp === '' || $tekst === '') {
                throw new RuntimeException('Onderwerp en tekst zijn verplicht voor ' . $mailtype . '.');
            }
            if (strlen($onderwerp) > 255 || preg_match('/[\r\n]/', $onderwerp)) {
                throw new RuntimeException('Het onderwerp voor ' . $mailtype . ' is te lang of bevat een regeleinde.');
            }
            if (strlen($tekst) > 200000) {
                throw new RuntimeException('De tekst voor ' . $mailtype . ' is te groot.');
            }
            $nieuweMailteksten[$mailtype] = ['onderwerp' => $onderwerp, 'tekst' => $tekst];
        }
        $json = json_encode($nieuweMailteksten, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // Bewaar eerst de laatst geldige versie; een mislukte write kan zo geen tekst vernietigen.
        clearstatcache(true, $mailtekstenBestand);
        if (is_file($mailtekstenBestand)) {
            $backupTijdstip = date('Ymd-His');
            $backupBestand = $mailtekstenMap . '/mailteksten-backup-' . $backupTijdstip . '.json';
            $backupVolgnummer = 1;
            while (file_exists($backupBestand)) {
                $backupBestand = $mailtekstenMap . '/mailteksten-backup-' . $backupTijdstip . '-' . $backupVolgnummer . '.json';
                $backupVolgnummer++;
            }
            if (!copy($mailtekstenBestand, $backupBestand)) {
                throw new RuntimeException('Backup van JSON/' . $mailtekstenBestandsnaam . ' kon niet worden gemaakt.');
            }
            $backupBestandsnaam = basename($backupBestand);
        }
        if (file_put_contents($mailtekstenBestand, $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('JSON/' . $mailtekstenBestandsnaam . ' kon niet worden geschreven.');
        }
        $backupBestanden = glob($mailtekstenMap . '/mailteksten-backup-*.json') ?: [];
        usort($backupBestanden, static fn (string $eersteBestand, string $tweedeBestand): int => strnatcmp(basename($tweedeBestand), basename($eersteBestand)));
        foreach (array_slice($backupBestanden, 3) as $oudBackupBestand) {
            if (!unlink($oudBackupBestand)) {
                throw new RuntimeException('Oude backup ' . basename($oudBackupBestand) . ' kon niet worden verwijderd.');
            }
        }
        $mailtekstenOpslaanGelukt = true;
        clearstatcache(true, $mailtekstenBestand);
        $mailtekstenGewijzigdOp = (new DateTimeImmutable('@' . filemtime($mailtekstenBestand)))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i:s');
        $mailteksten = $nieuweMailteksten;
        $toelatingsOnderwerp = $mailteksten['toelaten']['onderwerp'];
        $toelatingsMail = $mailteksten['toelaten']['tekst'];
        $standaardOnderwerp = $mailteksten['uitnodigen']['onderwerp'];
        $standaardMail = $mailteksten['uitnodigen']['tekst'];
        $standaardAfwijzingsOnderwerp = $mailteksten['afwijzen']['onderwerp'];
        $standaardAfwijzingsMail = $mailteksten['afwijzen']['tekst'];
        $instrumentNietNodigOnderwerp = $mailteksten['instrument_niet_nodig']['onderwerp'];
        $instrumentNietNodigMail = $mailteksten['instrument_niet_nodig']['tekst'];
        $vrijgekomenPlaatsBezetOnderwerp = $mailteksten['vrijgekomen_plaats_bezet']['onderwerp'];
        $vrijgekomenPlaatsBezetMail = $mailteksten['vrijgekomen_plaats_bezet']['tekst'];
        $melding = 'De vijf mailteksten zijn opgeslagen in JSON/' . $mailtekstenBestandsnaam . '.';
        if ($backupBestandsnaam !== null) {
            $melding .= ' De vorige versie staat in JSON/' . $backupBestandsnaam . '.';
        }
    } catch (Throwable $e) {
        $melding = 'Mailteksten niet opgeslagen: ' . $e->getMessage();
    }
}

// Verwerk wijzigingen en verstuur alleen na expliciete keuze een mail.
if (isset($_POST['actie'], $_POST['deelnemer_id'], $_POST['activiteit_id'])) {
    $deelnemerId = (int) $_POST['deelnemer_id'];
    $activiteitId = (int) $_POST['activiteit_id'];
    $actie = (string) $_POST['actie'];
    $testModus = ($_POST['testmodus'] ?? '') === '1';
    $status = $_POST['status'] ?? null;
    $partijWaarde = $_POST['partij'] ?? '';
    $instrumentWaarde = $_POST['instrument_id'] ?? '0';

    // Controleer alle identifiers tegen de gegevens die deze beheerpagina zelf aanbiedt.
    $geldigeActiviteitIds = array_map('intval', array_column($activiteiten, 'id'));
    $geldigeInstrumentIds = array_map('intval', array_column($instrumenten, 'id'));
    if ($deelnemerId < 1 || !in_array($activiteitId, $geldigeActiviteitIds, true)) {
        http_response_code(400);
        exit('Ongeldige deelnemer of activiteit.');
    }
    if (!is_string($status) || !in_array($status, ['ja', 'nee', 'misschien'], true)) {
        http_response_code(400);
        exit('Ongeldige deelnemersstatus.');
    }
    if (!is_string($partijWaarde) || strlen($partijWaarde) > 100) {
        http_response_code(400);
        exit('Ongeldige of te lange partij-aanduiding.');
    }
    $partij = trim($partijWaarde) ?: null;
    if (!is_scalar($instrumentWaarde) || !preg_match('/^\d+$/', (string) $instrumentWaarde)) {
        http_response_code(400);
        exit('Ongeldig instrument.');
    }
    $instrumentId = (int) $instrumentWaarde ?: null;
    if ($instrumentId !== null && !in_array($instrumentId, $geldigeInstrumentIds, true)) {
        http_response_code(400);
        exit('Onbekend instrument.');
    }
    $stmt = $pdo->prepare('SELECT status FROM activiteit_deelnemers WHERE activiteit_id = ? AND deelnemer_id = ?');
    $stmt->execute([$activiteitId, $deelnemerId]);
    $oudeStatus = $stmt->fetchColumn();
    if ($oudeStatus === false) {
        http_response_code(404);
        exit('Deze deelnemer is niet aan de gekozen activiteit gekoppeld.');
    }
    if ($actie === 'vrijgekomen_plaats_bezet_met_mail') {
        $stmt = $pdo->prepare("SELECT 1 FROM activiteit_deelnemers WHERE activiteit_id = ? AND deelnemer_id = ? AND status IN ('ja', 'misschien') AND uitnodiging_verstuurd_op IS NOT NULL");
        $stmt->execute([$activiteitId, $deelnemerId]);
        if (!$stmt->fetchColumn()) {
            http_response_code(400);
            exit('Deze actie is alleen beschikbaar voor deelnemers met een verstuurde uitnodiging.');
        }
    }

    $opgeslagenStatus = null;
    if ($actie === 'status_opslaan') {
        if ($status === 'nee') {
            $stmt = $pdo->prepare('UPDATE activiteit_deelnemers SET instrument_id = ?, partij = ?, beschikbaar_sinds = NULL, status = ?, toegelaten = 0 WHERE activiteit_id = ? AND deelnemer_id = ?');
            $stmt->execute([$instrumentId, $partij, $status, $activiteitId, $deelnemerId]);
        } else {
            $stmt = $pdo->prepare("UPDATE activiteit_deelnemers SET instrument_id = ?, partij = ?, beschikbaar_sinds = CASE WHEN status = 'nee' THEN CURRENT_TIMESTAMP ELSE beschikbaar_sinds END, status = ? WHERE activiteit_id = ? AND deelnemer_id = ?");
            $stmt->execute([$instrumentId, $partij, $status, $activiteitId, $deelnemerId]);
        }
        $opgeslagenStatus = $status;
        $melding = 'Status van deelnemer opgeslagen.';
    } elseif ($actie === 'toelating_intrekken') {
        $toegelatenWaarde = $status === 'nee' ? 0 : null;
        $stmt = $pdo->prepare("UPDATE activiteit_deelnemers SET instrument_id = ?, partij = ?, beschikbaar_sinds = CASE WHEN ? = 'nee' THEN NULL WHEN status = 'nee' THEN CURRENT_TIMESTAMP ELSE beschikbaar_sinds END, status = ?, toegelaten = ? WHERE activiteit_id = ? AND deelnemer_id = ?");
        $stmt->execute([$instrumentId, $partij, $status, $status, $toegelatenWaarde, $activiteitId, $deelnemerId]);
        $opgeslagenStatus = $status;
        $melding = 'Toelating van deelnemer ingetrokken; de deelnemer is weer onbeoordeeld.';
    } elseif ($actie === 'toelaten' && $status === 'ja') {
        $stmt = $pdo->prepare("UPDATE activiteit_deelnemers SET instrument_id = ?, partij = ?, beschikbaar_sinds = CASE WHEN status = 'nee' THEN CURRENT_TIMESTAMP ELSE beschikbaar_sinds END, status = ?, toegelaten = 1 WHERE activiteit_id = ? AND deelnemer_id = ?");
        $stmt->execute([$instrumentId, $partij, $status, $activiteitId, $deelnemerId]);
        $opgeslagenStatus = $status;
        $melding = 'Deelnemer toegelaten zonder e-mail.';
    } elseif ($actie === 'afwijzen' && in_array($status, ['ja', 'misschien'], true)) {
        $stmt = $pdo->prepare("UPDATE activiteit_deelnemers SET instrument_id = ?, partij = ?, beschikbaar_sinds = CASE WHEN status = 'nee' THEN CURRENT_TIMESTAMP ELSE beschikbaar_sinds END, status = ?, toegelaten = 0 WHERE activiteit_id = ? AND deelnemer_id = ?");
        $stmt->execute([$instrumentId, $partij, $status, $activiteitId, $deelnemerId]);
        $opgeslagenStatus = $status;
        $melding = 'Deelnemer afgewezen zonder e-mail.';
    } elseif ($actie === 'instrument_niet_nodig_met_mail' && in_array($status, ['ja', 'misschien'], true)) {
        $stmt = $pdo->prepare("UPDATE activiteit_deelnemers SET instrument_id = ?, partij = ?, beschikbaar_sinds = NULL, status = 'nee', toegelaten = 0 WHERE activiteit_id = ? AND deelnemer_id = ?");
        $stmt->execute([$instrumentId, $partij, $activiteitId, $deelnemerId]);
        $opgeslagenStatus = 'nee';
    } elseif (($actie === 'uitnodigen' && $status === 'misschien') || ($actie === 'afwijzen_met_mail' && in_array($status, ['ja', 'misschien'], true)) || ($actie === 'toelaten_met_mail' && in_array($status, ['ja', 'misschien'], true))) {
        $stmt = $pdo->prepare("UPDATE activiteit_deelnemers SET instrument_id = ?, partij = ?, beschikbaar_sinds = CASE WHEN status = 'nee' THEN CURRENT_TIMESTAMP ELSE beschikbaar_sinds END, status = ? WHERE activiteit_id = ? AND deelnemer_id = ?");
        $stmt->execute([$instrumentId, $partij, $status, $activiteitId, $deelnemerId]);
        $opgeslagenStatus = $status;
    }
    if ($opgeslagenStatus !== null && $opgeslagenStatus !== $oudeStatus) {
        $pdo->prepare('UPDATE deelnemers SET beschikbaarheid_gewijzigd_op = CURRENT_TIMESTAMP WHERE id = ?')->execute([$deelnemerId]);
    }

    // Vul de gekozen mail in en pas de persoonlijke velden toe.
    if (($actie === 'uitnodigen' && $status === 'misschien') || ($actie === 'afwijzen_met_mail' && in_array($status, ['ja', 'misschien'], true)) || ($actie === 'toelaten_met_mail' && in_array($status, ['ja', 'misschien'], true)) || ($actie === 'instrument_niet_nodig_met_mail' && in_array($status, ['ja', 'misschien'], true)) || $actie === 'vrijgekomen_plaats_bezet_met_mail') {
        $stmt = $pdo->prepare('SELECT d.voornaam, d.achternaam, d.email, a.datum, a.plaats, a.omschrijving, ad.partij, i.naam AS instrument FROM activiteit_deelnemers ad JOIN deelnemers d ON d.id = ad.deelnemer_id JOIN activiteiten a ON a.id = ad.activiteit_id LEFT JOIN instrumenten i ON i.id = ad.instrument_id WHERE ad.activiteit_id = ? AND ad.deelnemer_id = ?');
        $stmt->execute([$activiteitId, $deelnemerId]);
        $speler = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$speler || !filter_var($speler['email'], FILTER_VALIDATE_EMAIL)) {
            $melding = 'Geen geldig e-mailadres voor deze speler.';
        } else {
            $mailtype = match ($actie) {
                'toelaten_met_mail' => 'toelating',
                'uitnodigen' => 'bevestiging',
                'instrument_niet_nodig_met_mail' => 'instrument_niet_nodig',
                'vrijgekomen_plaats_bezet_met_mail' => 'vrijgekomen_plaats_bezet',
                default => 'afwijzing',
            };
            $mailTrackingtype = match ($actie) {
                'toelaten_met_mail' => 'bevestiging',
                'afwijzen_met_mail' => 'afwijzing',
                default => null,
            };
            $naam = htmlspecialchars($speler['voornaam'], ENT_QUOTES, 'UTF-8');
            $datum = nederlandseDatumZonderJaar((string) $speler['datum']);
            $partij = $speler['partij'] ? ' Je speelt partij ' . htmlspecialchars($speler['partij'], ENT_QUOTES, 'UTF-8') . '.' : '';
            $partijTekst = $speler['partij'] ? '&nbsp;' . htmlspecialchars($speler['partij'], ENT_QUOTES, 'UTF-8') : '';
            $uitnodigingAfgehandeld = true;
            $smtpDebug = [];
            $mailer = null;
            $mailTrackingFout = false;
            try {
                if ($gmailAppWachtwoord === '') {
                    throw new RuntimeException('Gmail-app-wachtwoord ontbreekt in de configuratie.');
                }
                $mailer = new PHPMailer\PHPMailer\PHPMailer(true);
                $mailer->isSMTP();
                $mailer->Host = 'send.one.com';
                $mailer->SMTPAuth = true;
                $mailer->Username = $gmailGebruikersnaam;
                $mailer->Password = $gmailAppWachtwoord;
                $mailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
                $mailer->Port = 465;
                $mailer->Timeout = 5;
                $mailer->SMTPKeepAlive = false;
                $mailer->SMTPDebug = 0;
                $mailer->Debugoutput = static function (string $bericht) use (&$smtpDebug): void {
                    $smtpDebug[] = trim($bericht);
                };
                $mailer->CharSet = 'UTF-8';
                $mailer->setFrom($mailer->Username, 'Mozart op Zaterdag');
                $mailer->addReplyTo($mailer->Username, 'Mozart op Zaterdag');
                if ($testModus) {
                    $ontvangerEmail = 'dirkjan@pellegrina.net';
                    $mailer->addAddress($ontvangerEmail, 'Dirkjan Horringa');
                } else {
                    $ontvangerEmail = $speler['email'];
                    $mailer->addAddress($ontvangerEmail, trim($speler['voornaam'] . ' ' . $speler['achternaam']));
                    if (strcasecmp($ontvangerEmail, 'info@mozartopzaterdag.nl') !== 0) {
                        $mailer->addCC('info@mozartopzaterdag.nl', 'Mozart op Zaterdag');
                    }
                }
                $mailer->isHTML(true);
                $onderwerpWaarde = $_POST['mail_' . $mailtype . '_onderwerp'] ?? '';
                $mailWaarde = $_POST['mail_' . $mailtype . '_tekst'] ?? '';
                if (!is_string($onderwerpWaarde) || !is_string($mailWaarde)) {
                    throw new RuntimeException('De mailinhoud heeft een ongeldig formaat.');
                }
                $ingevuldOnderwerp = trim($onderwerpWaarde);
                $ingevuldeMail = trim($mailWaarde);
                if (strlen($ingevuldOnderwerp) > 255 || preg_match('/[\r\n]/', $ingevuldOnderwerp) || strlen($ingevuldeMail) > 200000) {
                    throw new RuntimeException('De mailinhoud is te lang of het onderwerp bevat een regeleinde.');
                }
                $standaardTekstVoorType = match ($mailtype) {
                    'toelating' => $toelatingsMail,
                    'bevestiging' => $standaardMail,
                    'instrument_niet_nodig' => $instrumentNietNodigMail,
                    'vrijgekomen_plaats_bezet' => $vrijgekomenPlaatsBezetMail,
                    default => $standaardAfwijzingsMail,
                };
                $standaardOnderwerpVoorType = match ($mailtype) {
                    'toelating' => $toelatingsOnderwerp,
                    'bevestiging' => $standaardOnderwerp,
                    'instrument_niet_nodig' => $instrumentNietNodigOnderwerp,
                    'vrijgekomen_plaats_bezet' => $vrijgekomenPlaatsBezetOnderwerp,
                    default => $standaardAfwijzingsOnderwerp,
                };
                $mailTekst = $ingevuldeMail ?: $standaardTekstVoorType;
                $mailOnderwerp = $ingevuldOnderwerp ?: $standaardOnderwerpVoorType;
                $mailTekstRuw = $mailTekst;
                $mailOnderwerpRuw = $mailOnderwerp;
                $plaats = match ($speler['plaats']) {
                    'Marnixzaal' => 'de Marnixzaal aan het Domplein',
                    'Stadsklooster' => 'het Stadsklooster',
                    default => $speler['plaats'],
                };
                $aanmeldlink = 'https://mozartopzaterdag.nl/deelnemers_aanmelden.php?email=' . rawurlencode($speler['email']);
                $activiteitUrl = 'https://mozartopzaterdag.nl/' . date('Y-m-d', strtotime($speler['datum'])) . '/';
                $invoegcodes = ['{{voornaam}}', '{{achternaam}}', '{{datum}}', '{{plaats}}', '{{instrument}}', '{{partij_tekst}}', '{{omschrijving}}', '{{aanmeldlink}}', '{{activiteit_url}}', '{voornaam}', '{achternaam}', '{datum}', '{plaats}', '{instrument}', '{partij}'];
                $invoegwaarden = [$naam, htmlspecialchars($speler['achternaam'], ENT_QUOTES, 'UTF-8'), $datum, htmlspecialchars($plaats, ENT_QUOTES, 'UTF-8'), htmlspecialchars($speler['instrument'] ?? '', ENT_QUOTES, 'UTF-8'), $partijTekst, htmlspecialchars($speler['omschrijving'] ?? '', ENT_QUOTES, 'UTF-8'), $aanmeldlink, $activiteitUrl, $naam, htmlspecialchars($speler['achternaam'], ENT_QUOTES, 'UTF-8'), $datum, htmlspecialchars($plaats, ENT_QUOTES, 'UTF-8'), htmlspecialchars($speler['instrument'] ?? '', ENT_QUOTES, 'UTF-8'), $partij];
                // Kopie voor Dirkjan: alleen de aanhef ingevuld ('Beste ...'), overige velden blanco.
                $invoegwaardenGeneriek = array_map(
                    static fn (string $code): string => in_array($code, ['{{voornaam}}', '{voornaam}'], true) ? '...' : '',
                    $invoegcodes
                );
                $mailTekstGeneriek = str_replace($invoegcodes, $invoegwaardenGeneriek, $mailTekstRuw);
                $mailOnderwerpGeneriek = str_replace($invoegcodes, $invoegwaardenGeneriek, $mailOnderwerpRuw);
                $mailTekst = str_replace($invoegcodes, $invoegwaarden, $mailTekst);
                $mailOnderwerp = str_replace($invoegcodes, $invoegwaarden, $mailOnderwerp);
                $mailer->Subject = ($testModus ? '[TEST] ' : '') . html_entity_decode(strip_tags($mailOnderwerp), ENT_QUOTES, 'UTF-8');
                $mailer->Body = $mailTekst;
                $plainMailTekst = preg_replace('/<a\s+[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', '$2 ($1)', $mailTekst);
                $mailer->AltBody = trim(html_entity_decode(strip_tags($plainMailTekst), ENT_QUOTES, 'UTF-8'));
                $trackingToken = bin2hex(random_bytes(32));
                if (!$testModus && !reserveerMailVerzending($pdo, $trackingToken, $activiteitId, $deelnemerId, $ontvangerEmail)) {
                    throw new RuntimeException('Aan ' . $ontvangerEmail . ' is in de afgelopen vijf minuten al een mail verzonden.');
                }
                $mailer->send();
                if (!$testModus && $mailTrackingtype !== null) {
                    try {
                        markeerMailtype($pdo, $trackingToken, $mailTrackingtype);
                    } catch (Throwable $e) {
                        error_log('Beschikbaarheid: mail verzonden, maar mailtype niet geregistreerd: ' . $e->getMessage());
                        $mailTrackingFout = true;
                    }
                }
                if (!$testModus && strcasecmp($speler['email'], 'dirkjan@pellegrina.net') !== 0) {
                    $mailer->clearAddresses();
                    $mailer->clearCCs();
                    $mailer->clearAttachments();
                    $mailer->addAddress('dirkjan@pellegrina.net', 'Dirkjan Horringa');
                    $mailer->Subject = html_entity_decode(strip_tags($mailOnderwerpGeneriek), ENT_QUOTES, 'UTF-8');
                    $mailer->Body = $mailTekstGeneriek;
                    $mailer->AltBody = trim(html_entity_decode(strip_tags($mailTekstGeneriek), ENT_QUOTES, 'UTF-8'));
                    $mailer->send();
                }
                if ($actie === 'vrijgekomen_plaats_bezet_met_mail' && !$testModus) {
                    try {
                        $stmt = $pdo->prepare("UPDATE activiteit_deelnemers SET beschikbaar_sinds = NULL, status = 'nee', toegelaten = 0 WHERE activiteit_id = ? AND deelnemer_id = ? AND status IN ('ja', 'misschien') AND uitnodiging_verstuurd_op IS NOT NULL");
                        $stmt->execute([$activiteitId, $deelnemerId]);
                        $uitnodigingAfgehandeld = $stmt->rowCount() === 1;
                        if ($uitnodigingAfgehandeld) {
                            $pdo->prepare('UPDATE deelnemers SET beschikbaarheid_gewijzigd_op = CURRENT_TIMESTAMP WHERE id = ?')->execute([$deelnemerId]);
                        }
                    } catch (PDOException $e) {
                        error_log('Beschikbaarheid: mail verzonden, maar uitnodigingsstatus niet bijgewerkt: ' . $e->getMessage());
                        $uitnodigingAfgehandeld = false;
                    }
                }
                if ($actie === 'uitnodigen' && !$testModus) {
                    $stmt = $pdo->prepare('UPDATE activiteit_deelnemers SET uitnodiging_verstuurd_op = NOW() WHERE activiteit_id = ? AND deelnemer_id = ?');
                    $stmt->execute([$activiteitId, $deelnemerId]);
                }
                if ($testModus) {
                    $melding = 'Testmail alleen naar dirkjan@pellegrina.net verstuurd.';
                } elseif ($actie === 'toelaten_met_mail') {
                    $melding = 'Bevestigingsmail verstuurd met kopie naar Dirkjan; toelatingsstatus blijft ongewijzigd.';
                } elseif ($actie === 'uitnodigen') {
                    $melding = 'Uitnodiging verstuurd met kopie naar Dirkjan; toelating blijft onbeoordeeld.';
                } elseif ($actie === 'instrument_niet_nodig_met_mail') {
                    $melding = 'Mail over niet benodigd instrument verstuurd met kopie naar Dirkjan; toelating blijft ongewijzigd.';
                } elseif ($actie === 'vrijgekomen_plaats_bezet_met_mail') {
                    $melding = $testModus
                        ? 'Testmail alleen naar dirkjan@pellegrina.net verstuurd; de deelnemersstatus is ongewijzigd.'
                        : ($uitnodigingAfgehandeld
                            ? 'Mail dat de vrijgekomen plaats alweer bezet is verstuurd met kopie naar Dirkjan; deelnemer is niet meer nodig.'
                            : 'Mail verstuurd, maar de deelnemersstatus kon niet worden bijgewerkt. Controleer de status handmatig.');
                } else {
                    $melding = 'Afwijzingsmail verstuurd met kopie naar Dirkjan; toelatingsstatus blijft ongewijzigd.';
                }
                if ($mailTrackingFout) {
                    $melding .= ' De mailindicator kon niet worden geregistreerd.';
                }
            } catch (PHPMailer\PHPMailer\Exception $e) {
                $smtpFout = $mailer instanceof PHPMailer\PHPMailer\PHPMailer ? $mailer->ErrorInfo : implode(' | ', $smtpDebug);
                error_log('Beschikbaarheid: PHPMailer-fout: ' . $e->getMessage() . ' SMTP: ' . $smtpFout);
                $melding = 'Mail niet verstuurd. De technische details zijn vastgelegd in het serverlog.';
            } catch (RuntimeException $e) {
                $melding = 'Mail niet verstuurd: ' . $e->getMessage();
            } catch (Throwable $e) {
                error_log('Beschikbaarheid: onverwachte mailfout: ' . $e->getMessage() . ' SMTP: ' . implode(' | ', $smtpDebug));
                $melding = 'Mail niet verstuurd. De technische details zijn vastgelegd in het serverlog.';
            }
        }
    }
}

// Voorkom dat vernieuwen van de pagina dezelfde mutatie of mail nogmaals uitvoert.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $_SESSION['beschikbaarheid_melding'] = $melding;
    if ($mailtekstenOpslaanGelukt) {
        $_SESSION['beschikbaarheid_mailteksten_opgeslagen'] = true;
    }
    $redirectParameters = ['activiteit_id' => $activiteitId, 'toon' => $toonModus];
    header('Location: beschikbaarheid.php?' . http_build_query($redirectParameters));
    exit;
}

$gekozenActiviteit = null;
foreach ($activiteiten as $activiteit) if ((int) $activiteit['id'] === $activiteitId) $gekozenActiviteit = $activiteit;
// Laat beschikbare spelers zien volgens instrumentvolgorde en aanmeldmoment.
$spelers = [];
if ($gekozenActiviteit) {
    $filter = $toonModus === 'toegelaten' ? 'ad.toegelaten = 1' : "ad.status IN ('ja', 'misschien')";
    $stmt = $pdo->prepare("SELECT d.id, d.voornaam, d.achternaam, d.email, ad.status, ad.toegelaten,
        ad.uitnodiging_verstuurd_op, ad.beschikbaar_sinds,
        COALESCE(ad.instrument_id, di.instrument_id) AS instrument_id, ad.partij, i.naam AS instrument
        FROM activiteit_deelnemers ad
        JOIN deelnemers d ON d.id = ad.deelnemer_id
        LEFT JOIN (SELECT deelnemer_id, MIN(instrument_id) AS instrument_id FROM deelnemer_instrumenten GROUP BY deelnemer_id) di ON di.deelnemer_id = d.id
        LEFT JOIN instrumenten i ON i.id = COALESCE(ad.instrument_id, di.instrument_id)
        WHERE ad.activiteit_id = ? AND ad.status <> 'nee' AND $filter
        ORDER BY CASE WHEN i.id IS NULL THEN 1 ELSE 0 END,
        CASE WHEN LOWER(TRIM(i.naam)) = 'pauken' THEN COALESCE((SELECT MIN(i2.id) FROM instrumenten i2 WHERE LOWER(TRIM(i2.naam)) LIKE 'trompet%'), i.id) ELSE i.id END,
        CASE WHEN LOWER(TRIM(i.naam)) = 'pauken' THEN 1 ELSE 0 END, i.id,
        CASE WHEN ad.beschikbaar_sinds IS NULL THEN 1 ELSE 0 END, ad.beschikbaar_sinds,
        CASE WHEN LOWER(TRIM(i.naam)) = 'viool' AND LOWER(COALESCE(ad.partij, '')) REGEXP '2' THEN 2 WHEN LOWER(TRIM(i.naam)) = 'viool' THEN 1 ELSE 0 END,
        CASE WHEN LOWER(COALESCE(ad.partij, '')) REGEXP 'concertmeester|aanvoerder' THEN 0 ELSE 1 END,
        CASE WHEN TRIM(COALESCE(ad.partij, '')) = '' THEN 1 ELSE 0 END, ad.partij, d.achternaam, d.voornaam");
    $stmt->execute([$activiteitId]);
    $spelers = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$mailtypesPerDeelnemer = [];
if ($gekozenActiviteit && $spelers !== []) {
    $deelnemerIds = array_values(array_map('intval', array_column($spelers, 'id')));
    $placeholders = implode(',', array_fill(0, count($deelnemerIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT mt.deelnemer_id, mt.mailtype, mp.toegelaten AS halfjaar_toegelaten
         FROM mail_tracking mt
         LEFT JOIN mail_tracking_plaatsingen mp ON mp.token = mt.token AND mp.activiteit_id = ?
         WHERE mt.deelnemer_id IN ($placeholders)
           AND mt.verzonden_op IS NOT NULL
           AND (
               (mt.activiteit_id = ? AND mt.mailtype IN ('bevestiging', 'afwijzing'))
               OR (mt.mailtype = 'halfjaar_plaatsingen' AND mp.token IS NOT NULL)
           )"
    );
    $stmt->execute([$activiteitId, ...$deelnemerIds, $activiteitId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $mailTracking) {
        $mailtype = $mailTracking['mailtype'];
        if ($mailtype === 'halfjaar_plaatsingen') {
            $mailtype = (int) $mailTracking['halfjaar_toegelaten'] === 1 ? 'bevestiging' : 'afwijzing';
        }
        $mailtypesPerDeelnemer[(int) $mailTracking['deelnemer_id']][$mailtype] = true;
    }
}
$onbeoordeeldeDeelnemers = array_map('intval', array_column(array_filter($spelers, static fn (array $speler): bool => $speler['toegelaten'] === null), 'id'));
$countToegeilaten = count(array_filter($spelers, static fn (array $speler): bool => (int) $speler['toegelaten'] === 1));
$countJaMisschien = count($spelers);
$uitgenodigdeDeelnemerIds = array_values(array_map(
    'intval',
    array_column(array_filter($spelers, static fn (array $speler): bool => $speler['uitnodiging_verstuurd_op'] !== null), 'id')
));
$vulMailTemplate = static function (string $template, array $speler, array $activiteit): string {
    $voornaam = htmlspecialchars($speler['voornaam'] ?? '', ENT_QUOTES, 'UTF-8');
    $achternaam = htmlspecialchars($speler['achternaam'] ?? '', ENT_QUOTES, 'UTF-8');
    $datum = nederlandseDatumZonderJaar((string) $activiteit['datum']);
    $plaats = match ($activiteit['plaats'] ?? '') {
        'Marnixzaal' => 'de Marnixzaal aan het Domplein',
        'Stadsklooster' => 'het Stadsklooster',
        default => $activiteit['plaats'] ?? '',
    };
    $plaats = htmlspecialchars($plaats, ENT_QUOTES, 'UTF-8');
    $instrument = htmlspecialchars($speler['instrument'] ?? '', ENT_QUOTES, 'UTF-8');
    $partij = $speler['partij'] ?? '';
    $partijTekst = $partij !== '' ? '&nbsp;' . htmlspecialchars($partij, ENT_QUOTES, 'UTF-8') : '';
    $partijVolzin = $partij !== '' ? ' Je speelt partij ' . htmlspecialchars($partij, ENT_QUOTES, 'UTF-8') . '.' : '';
    $omschrijving = htmlspecialchars($activiteit['omschrijving'] ?? '', ENT_QUOTES, 'UTF-8');
    $aanmeldlink = 'https://mozartopzaterdag.nl/deelnemers_aanmelden.php?email=' . rawurlencode($speler['email'] ?? '');
    $activiteitUrl = 'https://mozartopzaterdag.nl/' . date('Y-m-d', strtotime($activiteit['datum'])) . '/';

    return str_replace(
        ['{{voornaam}}', '{{achternaam}}', '{{datum}}', '{{plaats}}', '{{instrument}}', '{{partij_tekst}}', '{{omschrijving}}', '{{aanmeldlink}}', '{{activiteit_url}}', '{{partij}}', '{voornaam}', '{achternaam}', '{datum}', '{plaats}', '{instrument}', '{partij}'],
        [$voornaam, $achternaam, $datum, $plaats, $instrument, $partijTekst, $omschrijving, $aanmeldlink, $activiteitUrl, $partijVolzin, $voornaam, $achternaam, $datum, $plaats, $instrument, $partijVolzin],
        $template
    );
};
?>
<!DOCTYPE html>
<html lang="nl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Beschikbaarheid</title><link href="/css/moz.css" rel="stylesheet" type="text/css"><style>
.tabel-scroll{max-height:90vh;overflow:auto}.tabel-scroll th{position:sticky;top:0;z-index:2;background:#fff}.tabel-scroll th:first-child{position:sticky;left:0;z-index:3;background:#fff}.tabel-scroll td:first-child{position:sticky;left:0;z-index:1;background:#fff}.mail-knop{margin:.15em}.toegelaten-vinkje{color:#198754;font-size:1.25em;font-weight:bold;margin-left:.35em}details.mail-editor{display:inline-block;margin:.15em 0;vertical-align:middle}details.mail-editor summary{display:inline-flex;align-items:center;justify-content:center;cursor:pointer;color:#fff;height:2.2em;min-width:4.5em;padding:0 .6em;border-radius:2px;list-style:none;box-sizing:border-box}details.mail-editor summary::-webkit-details-marker{display:none}.mail-bewerk-groen summary{background:#198754}.mail-bewerk-rood summary{background:#dc3545}details.mail-editor[open] > :not(summary){position:fixed;left:50%;transform:translateX(-50%);z-index:10;width:min(90vw,700px);box-sizing:border-box}details.mail-editor[open] > input{top:12vh;padding:.6em;background:#fff;border:1px solid #777}details.mail-editor[open] > textarea{top:calc(12vh + 3.6em);height:65vh;padding:.6em;background:#fff;border:1px solid #777;resize:vertical}
.mail-modal { display: none; position: fixed; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 100; align-items: center; justify-content: center; }
.mail-modal.active { display: flex; }
.mail-modal-content { background: #fff; border-radius: 4px; box-sizing: border-box; width: min(90vw, 700px); max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 4px 6px rgba(0,0,0,0.3); }
.mail-modal-header { padding: 1em; border-bottom: 1px solid #ddd; display: flex; justify-content: space-between; align-items: center; background: #f9f9f9; }
.mail-modal-header h3 { margin: 0; font-size: 1.1em; }
.mail-modal-close { background: #dc3545; color: white; border: none; width: 2.2em; height: 2.2em; border-radius: 50%; cursor: pointer; font-size: 1.2em; display: flex; align-items: center; justify-content: center; }
.mail-modal-close:hover { background: #c82333; }
.mail-modal-body { padding: 1em; overflow-y: auto; flex: 1; }
.mail-modal-body > input { width: 100%; margin-bottom: 1em; padding: 0.6em; border: 1px solid #777; box-sizing: border-box; }
.mail-modal-body > textarea { width: 100%; padding: 0.6em; border: 1px solid #777; box-sizing: border-box; resize: vertical; min-height: 300px; }
.mail-modal-footer { padding: 1em; border-top: 1px solid #ddd; display: flex; gap: 0.5em; justify-content: flex-end; background: #f9f9f9; }
.mail-modal-footer button { padding: 0.6em 1.2em; cursor: pointer; border-radius: 2px; border: none; font-size: 0.95em; }
.mail-modal-footer .mail-submit { background: #198754; color: white; }
.mail-modal-footer .mail-submit:hover { background: #157347; }
.mail-modal-footer .mail-cancel { background: #6c757d; color: white; }
.mail-modal-footer .mail-cancel:hover { background: #5c636a; }
td.acties { min-width: 32em; white-space: nowrap; }
td.acties > .mail-knop, td.acties > details { display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; height: 2.2em; padding: 0; line-height: 1; box-sizing: border-box; }
.tabel-scroll tr > td:last-child > .mail-knop { padding-left: 8px; padding-right: 8px; }
.tabel-scroll tr > td:last-child { min-width: 32em; white-space: nowrap; }
.tabel-scroll tr > td:last-child > .mail-knop, .tabel-scroll tr > td:last-child > details { display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; height: 2.2em; padding: 0 8px; line-height: 1; box-sizing: border-box; }
select[name="instrument_id"], select[name="status"], input[name="partij"] { background-color: transparent; }
.beschikbaar-sinds { width: 1%; white-space: nowrap; }
</style>
<style>.deelnemer-id{display:inline-block;margin-right:.4em;color:#777;font-size:.75em}.toegelaten-vinkje,.afgewezen-kruis,.onbeoordeeld-vraagteken{display:inline-flex;align-items:center;justify-content:center;width:1.35em;height:1.35em;margin-left:.35em;border-radius:50%;color:#fff;font-size:1em;font-weight:bold;line-height:1}.toegelaten-vinkje{background:#198754}.afgewezen-kruis{background:#dc3545}.onbeoordeeld-vraagteken{background:#ff9800}.mailteksten-beheer{margin:0 0 1em;border:1px solid #bbb}.mailteksten-beheer>summary{padding:.75em;cursor:pointer;font-weight:bold;background:#f1f1f1}.mailteksten-formulier{padding:1em}.mailtekst-sectie+ .mailtekst-sectie{margin-top:1.5em;padding-top:1.5em;border-top:1px solid #ccc}.mailtekst-sectie h4{margin:0 0 .75em}.mailtekst-sectie label{display:block;margin:.5em 0 .25em;font-weight:bold}.mailtekst-sectie input{width:100%;box-sizing:border-box}.mailtekst-hulp{margin:.5em 0 1em;color:#555}</style>
<script src="https://cdn.ckeditor.com/4.22.1/full-all/ckeditor.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var scrollSleutel = 'beschikbaarheid-scroll-' + window.location.pathname;
    var opgeslagenScrollPositie = sessionStorage.getItem(scrollSleutel);
    if (opgeslagenScrollPositie !== null) {
        sessionStorage.removeItem(scrollSleutel);
        requestAnimationFrame(function () {
            var positie = JSON.parse(opgeslagenScrollPositie);
            window.scrollTo(0, positie.windowY || 0);
            var tabelScroll = document.querySelector('.tabel-scroll');
            if (tabelScroll) {
                tabelScroll.scrollTop = positie.tabelY || 0;
                tabelScroll.scrollLeft = positie.tabelX || 0;
                var bewerkteInvoer = Array.from(tabelScroll.querySelectorAll('input[name="deelnemer_id"]')).find(function (invoer) {
                    return invoer.value === String(positie.deelnemerId);
                });
                var bewerkteRij = bewerkteInvoer?.closest('tr');
                if (bewerkteRij && typeof positie.rijOffset === 'number') {
                    tabelScroll.scrollTop += bewerkteRij.getBoundingClientRect().top - tabelScroll.getBoundingClientRect().top - positie.rijOffset;
                }
            }
        });
    }
    var bewaarScrollPositie = function (bewerkteRij) {
        var tabelScroll = document.querySelector('.tabel-scroll');
        var deelnemer = bewerkteRij?.querySelector('input[name="deelnemer_id"]');
        sessionStorage.setItem(scrollSleutel, JSON.stringify({
            windowY: window.scrollY,
            tabelY: tabelScroll ? tabelScroll.scrollTop : 0,
            tabelX: tabelScroll ? tabelScroll.scrollLeft : 0,
            deelnemerId: deelnemer?.value || null,
            rijOffset: tabelScroll && bewerkteRij ? bewerkteRij.getBoundingClientRect().top - tabelScroll.getBoundingClientRect().top : null
        }));
    };
    document.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', function () {
            bewaarScrollPositie(form.closest('tr'));
        });
    });

    var mailtekstenBeheer = document.getElementById('mailteksten-beheer');
    var mailtekstenEditorsGestart = false;
    var startMailtekstenEditors = function () {
        if (mailtekstenEditorsGestart || typeof CKEDITOR === 'undefined') return;
        mailtekstenEditorsGestart = true;
        document.querySelectorAll('.mailtekst-editor').forEach(function (editor) {
            CKEDITOR.replace(editor.id, {
                toolbar: 'Full',
                height: 260,
                versionCheck: false,
                allowedContent: true,
                removePlugins: 'cloudservices,easyimage,exportpdf'
            });
        });
    };
    if (mailtekstenBeheer?.open) startMailtekstenEditors();
    mailtekstenBeheer?.addEventListener('toggle', function () {
        if (mailtekstenBeheer.open) startMailtekstenEditors();
    });
    document.getElementById('mailteksten-formulier')?.addEventListener('submit', function () {
        if (typeof CKEDITOR === 'undefined') return;
        Object.keys(CKEDITOR.instances).forEach(function (naam) {
            CKEDITOR.instances[naam].updateElement();
        });
    });

    var testModusKnop = document.getElementById('testmodus-knop');
    testModusKnop?.addEventListener('click', function () {
        var actief = testModusKnop.dataset.actief !== '1';
        testModusKnop.dataset.actief = actief ? '1' : '0';
        testModusKnop.setAttribute('aria-pressed', actief ? 'true' : 'false');
        testModusKnop.textContent = actief
            ? 'Testmodus aan: mails alleen naar Dirkjan'
            : 'Testmodus uit';
        testModusKnop.classList.toggle('w3-orange', actief);
        testModusKnop.classList.toggle('w3-light-grey', !actief);
    });

    document.querySelectorAll('.status-selectie').forEach(function (selectie) {
        selectie.addEventListener('change', function () {
            if (!window.confirm('Status wijzigen naar ' + selectie.value + ' en opslaan?')) {
                selectie.value = selectie.dataset.huidigeStatus;
                return;
            }
            var rij = selectie.closest('tr');
            var form = document.createElement('form');
            form.method = 'post';
            form.action = window.location.href;
            var velden = {
                actie: 'status_opslaan',
                activiteit_id: rij.querySelector('input[name="activiteit_id"]')?.value || '',
                deelnemer_id: rij.querySelector('input[name="deelnemer_id"]')?.value || '',
                instrument_id: rij.querySelector('[name="instrument_id"]')?.value || '',
                status: selectie.value,
                partij: rij.querySelector('[name="partij"]')?.value || '',
                csrf_token: <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
            };
            Object.keys(velden).forEach(function (naam) {
                var veld = document.createElement('input');
                veld.type = 'hidden';
                veld.name = naam;
                veld.value = velden[naam];
                form.appendChild(veld);
            });
            document.body.appendChild(form);
            bewaarScrollPositie(rij);
            form.submit();
        });
    });

    new Set(<?= json_encode($uitgenodigdeDeelnemerIds) ?>).forEach(function (deelnemerId) {
        var rij = Array.from(document.querySelectorAll('.tabel-scroll tr')).find(function (kandidaat) {
            return kandidaat.querySelector('input[name="deelnemer_id"]')?.value === String(deelnemerId);
        });
        var actieCel = rij?.querySelector('td:last-child');
        if (!actieCel) return;
        var knop = document.createElement('button');
        knop.type = 'button';
        knop.className = 'w3-button w3-orange w3-small mail-knop mail-modal-btn';
        knop.dataset.modal = 'modal-vrijgekomen-plaats-bezet-' + deelnemerId;
        knop.dataset.type = 'vrijgekomen_plaats_bezet';
        knop.textContent = 'Niet meer nodig';
        actieCel.appendChild(knop);
    });

    document.querySelectorAll('.tabel-scroll tr').forEach(function (rij) {
        var naam = rij.querySelector('td:first-child');
        var deelnemer = rij.querySelector('input[name="deelnemer_id"]');
            var modalKnop = rij.querySelector('.mail-modal-btn');
            if (modalKnop && naam) {
                var modalOnderdelen = modalKnop.dataset.modal.split('-');
                var deelnemerId = Number(modalOnderdelen[modalOnderdelen.length - 1]);
            // Markeer onbeoordeelde deelnemers met oranje vraagteken
            if (<?= json_encode($onbeoordeeldeDeelnemers) ?>.includes(deelnemerId) && !naam.querySelector('.onbeoordeeld-vraagteken')) {
                var vraagteken = document.createElement('span');
                vraagteken.className = 'onbeoordeeld-vraagteken';
                vraagteken.title = 'Nog niet beoordeeld';
                vraagteken.setAttribute('aria-label', 'Nog niet beoordeeld');
                vraagteken.textContent = '?';
                naam.appendChild(vraagteken);
            }
        }
    });
    
    // Open het juiste mailvenster voor de gekozen deelnemer.
    var startPopupEditor = function (textarea) {
        if (!textarea || typeof CKEDITOR === 'undefined' || CKEDITOR.instances[textarea.id]) return;
        CKEDITOR.replace(textarea.id, {
            toolbar: 'Full',
            height: 260,
            versionCheck: false,
            allowedContent: true,
            removePlugins: 'cloudservices,easyimage,exportpdf'
        });
    };
    document.querySelectorAll('.mail-modal-btn').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var rij = btn.closest('tr');
            var form = rij.querySelector('form');
            var modalId = btn.dataset.modal;
            var modal = document.getElementById(modalId);
            var mailType = btn.dataset.type;
            
            if (!modal) return;
            modal.mailRow = rij;
            
            // Bewaar de rij zodat alleen de bijbehorende deelnemergegevens worden verstuurd.
            modal.classList.add('active');
            startPopupEditor(modal.querySelector('.mail-modal-tekst'));
        });
    });

    // Verstuur de mailtekst uit de modal via het formulier van de deelnemer.
    document.querySelectorAll('.mail-modal-submit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var modal = btn.closest('.mail-modal');
            var rij = modal.mailRow;
            if (!rij) return;
            if (btn.dataset.action === 'instrument_niet_nodig_met_mail' && !window.confirm('De status wordt op nee gezet en de mail wordt verstuurd. Doorgaan?')) return;

            var form = document.createElement('form');
            form.method = 'post';
            form.action = window.location.href;
            var velden = {
                activiteit_id: rij.querySelector('input[name="activiteit_id"]')?.value || '',
                deelnemer_id: rij.querySelector('input[name="deelnemer_id"]')?.value || '',
                instrument_id: rij.querySelector('[name="instrument_id"]')?.value || '',
                status: rij.querySelector('[name="status"]')?.value || '',
                partij: rij.querySelector('[name="partij"]')?.value || '',
                actie: btn.dataset.action,
                testmodus: testModusKnop?.dataset.actief === '1' ? '1' : '0',
                csrf_token: <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
            };
            velden['mail_' + btn.dataset.type + '_onderwerp'] = modal.querySelector('.mail-modal-onderwerp').value;
            var tekstVeld = modal.querySelector('.mail-modal-tekst');
            var editorInstantie = typeof CKEDITOR !== 'undefined' ? CKEDITOR.instances[tekstVeld.id] : null;
            velden['mail_' + btn.dataset.type + '_tekst'] = editorInstantie ? editorInstantie.getData() : tekstVeld.value;
            Object.keys(velden).forEach(function (naam) {
                var veld = document.createElement('input');
                veld.type = 'hidden';
                veld.name = naam;
                veld.value = velden[naam];
                form.appendChild(veld);
            });
            document.body.appendChild(form);
            bewaarScrollPositie(rij);
            form.submit();
        });
    });
    
    // Sluit een mailvenster met de sluit- of annuleerknop.
    document.querySelectorAll('.mail-modal-close, .mail-cancel').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var modal = btn.closest('.mail-modal');
            modal.classList.remove('active');
        });
    });
    
    // Sluit een mailvenster ook bij een klik op de verduisterde achtergrond.
    document.querySelectorAll('.mail-modal').forEach(function (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target === modal) {
                modal.classList.remove('active');
            }
        });
    });
});

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        document.querySelectorAll('.mail-modal.active').forEach(function (modal) {
            modal.classList.remove('active');
        });
    }
});
</script>
 </head><body><div class="w3-content w3-mobile w3-white w3-panel" style="max-width:1400px"><h3>Beschikbaarheid</h3>
<p class="mailtekst-hulp">Mailteksten <?= $mailtekstenZojuistOpgeslagen ? 'opgeslagen' : 'geladen' ?>: <strong><?= htmlspecialchars($mailtekstenVolledigPad, ENT_QUOTES, 'UTF-8') ?></strong> (versie <?= htmlspecialchars($mailtekstenGewijzigdOp, ENT_QUOTES, 'UTF-8') ?>)</p>
<?php $mailtekstenPaneelOpen = str_starts_with($melding, 'JSON geladen'); ?>
<details id="mailteksten-beheer" class="mailteksten-beheer"<?= $mailtekstenPaneelOpen ? ' open' : '' ?>>
<summary>Mailteksten bewerken</summary>
<form method="post" enctype="multipart/form-data" style="padding:1em 1em 0">
<input type="hidden" name="actie" value="mailteksten_json_laden">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
<label for="mailteksten_json">Andere mailteksten laden uit JSON</label><br>
<input class="w3-input w3-border" id="mailteksten_json" name="mailteksten_json" type="file" accept="application/json,.json" style="max-width:32em;display:inline-block">
<button class="w3-button w3-light-grey" type="submit">JSON laden</button>
</form>
<form id="mailteksten-formulier" class="mailteksten-formulier" method="post">
<input type="hidden" name="actie" value="mailteksten_opslaan">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
<p class="mailtekst-hulp">In onderwerp en mailtekst beschikbare invoegcodes: {{voornaam}}, {{achternaam}}, {{datum}}, {{plaats}}, {{instrument}}, {{partij_tekst}}, {{omschrijving}}, {{activiteit_url}} en {{aanmeldlink}}.</p>
<?php foreach (['toelaten' => 'Toelaten', 'uitnodigen' => 'Uitnodigen', 'afwijzen' => 'Afwijzen', 'instrument_niet_nodig' => 'Instrument niet nodig', 'vrijgekomen_plaats_bezet' => 'Vrijgekomen plaats alweer bezet'] as $mailtype => $mailtypeLabel): ?>
<section class="mailtekst-sectie">
<h4><?= $mailtypeLabel ?></h4>
<label for="mailtekst-<?= $mailtype ?>-onderwerp">Onderwerp</label>
<input class="w3-input w3-border" id="mailtekst-<?= $mailtype ?>-onderwerp" name="mailteksten[<?= $mailtype ?>][onderwerp]" value="<?= htmlspecialchars($mailteksten[$mailtype]['onderwerp'], ENT_QUOTES, 'UTF-8') ?>" maxlength="255" required>
<label for="mailtekst-<?= $mailtype ?>">Mailtekst</label>
<textarea class="mailtekst-editor" id="mailtekst-<?= $mailtype ?>" name="mailteksten[<?= $mailtype ?>][tekst]" required><?= htmlspecialchars($mailteksten[$mailtype]['tekst'], ENT_QUOTES, 'UTF-8') ?></textarea>
</section>
<?php endforeach; ?>
<button class="w3-button w3-blue w3-margin-top" type="submit">Alle mailteksten opslaan</button>
</form>
</details>
<button id="testmodus-knop" class="w3-button w3-light-grey w3-margin-bottom" type="button" data-actief="0" aria-pressed="false">Testmodus uit</button>
<?php if ($melding !== ''): ?><p class="w3-panel w3-pale-green w3-leftbar w3-border-green"><?= htmlspecialchars($melding) ?></p><?php endif; ?>
<form method="get"><label for="activiteit_id">Activiteit:</label><select class="w3-select" id="activiteit_id" name="activiteit_id" onchange="this.form.submit()" style="max-width:32em;display:inline-block"><?php foreach ($activiteiten as $activiteit): ?><option value="<?= (int) $activiteit['id'] ?>" <?= (int) $activiteit['id'] === $activiteitId ? 'selected' : '' ?>><?= htmlspecialchars(date('d-m-Y', strtotime($activiteit['datum'])) . ' - ' . $activiteit['plaats']) ?></option><?php endforeach; ?></select></form>
<?php if ($gekozenActiviteit): ?><p><?= htmlspecialchars($gekozenActiviteit['omschrijving'] ?? '') ?></p>
<?php $toggleWaarde = $toonModus === 'toegelaten' ? 'ja_misschien' : 'toegelaten'; $toggleTekst = $toonModus === 'toegelaten' ? 'Toon: ja/misschien (alle) (' . $countJaMisschien . ')' : 'Toon: alleen toegelaten (' . $countToegeilaten . ')'; $toggleButtonClass = $toonModus === 'toegelaten' ? 'w3-button w3-small w3-border w3-green' : 'w3-button w3-small w3-border w3-light-grey'; ?>
<form method="get" style="margin:0 0 12px"><input type="hidden" name="activiteit_id" value="<?= (int) $activiteitId ?>"><button class="<?= $toggleButtonClass ?>" type="submit" name="toon" value="<?= htmlspecialchars($toggleWaarde, ENT_QUOTES, 'UTF-8') ?>" title="<?= $toonModus === 'toegelaten' ? 'Klik om alle ja/misschien deelnemers te tonen' : 'Klik om alleen toegelaten deelnemers te tonen' ?>"><?= htmlspecialchars($toggleTekst) ?></button></form>
    <div class="tabel-scroll"><table class="w3-table w3-bordered w3-striped w3-small"><tr><th>Speler</th><th>Instrument</th><th>Status</th><th class="beschikbaar-sinds" title="Beschikbaar sinds">Sinds</th><th>Partij</th><th>Acties</th></tr>
<?php foreach ($spelers as $speler): ?><tr><form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="activiteit_id" value="<?= $activiteitId ?>"><input type="hidden" name="deelnemer_id" value="<?= (int) $speler['id'] ?>"><td><span class="deelnemer-id"><?= (int) $speler['id'] ?></span><?= htmlspecialchars($speler['voornaam'] . ' ' . $speler['achternaam']) ?><?php if ((int) $speler['toegelaten'] === 1): ?><span class="toegelaten-vinkje" title="Toegelaten" aria-label="Toegelaten">&#10003;</span><?php if (isset($mailtypesPerDeelnemer[(int) $speler['id']]['bevestiging']) || isset($mailtypesPerDeelnemer[(int) $speler['id']]['halfjaar_plaatsingen'])): ?><span title="Bevestigingsmail verstuurd" aria-label="Bevestigingsmail verstuurd" style="color:#198754;margin-left:.25em;font-size:1.15em">&#9993;</span><?php endif; ?><?php elseif (in_array($speler['toegelaten'], [0, '0'], true)): ?><span class="afgewezen-kruis" title="Afgewezen" aria-label="Afgewezen">&#10005;</span><?php if (isset($mailtypesPerDeelnemer[(int) $speler['id']]['afwijzing']) || isset($mailtypesPerDeelnemer[(int) $speler['id']]['halfjaar_plaatsingen'])): ?><span title="Afwijzingsmail verstuurd" aria-label="Afwijzingsmail verstuurd" style="color:#198754;margin-left:.25em;font-size:1.15em">&#9993;</span><?php endif; ?><?php endif; ?><?php if ($speler['status'] === 'misschien' && $speler['uitnodiging_verstuurd_op'] !== null): ?><span class="onbeoordeeld-vraagteken" title="Uitnodiging verstuurd" aria-label="Uitnodiging verstuurd">?</span><?php endif; ?></td><td><select class="w3-select" name="instrument_id"><option value="0">(onbekend)</option><?php foreach ($instrumenten as $instrument): ?><option value="<?= (int) $instrument['id'] ?>" <?= (int) $speler['instrument_id'] === (int) $instrument['id'] ? 'selected' : '' ?>><?= htmlspecialchars($instrument['naam']) ?></option><?php endforeach; ?></select></td><td><select class="w3-select status-selectie" name="status" data-huidige-status="<?= htmlspecialchars($speler['status'], ENT_QUOTES, 'UTF-8') ?>"><?php foreach (['ja', 'misschien', 'nee'] as $status): ?><option value="<?= $status ?>" <?= $speler['status'] === $status ? 'selected' : '' ?>><?= $status ?></option><?php endforeach; ?></select></td><td class="beschikbaar-sinds"><?= $speler['beschikbaar_sinds'] !== null ? htmlspecialchars(date('d-m-Y', strtotime($speler['beschikbaar_sinds']))) : '&mdash;' ?></td><td><input class="w3-input" type="text" name="partij" value="<?= htmlspecialchars($speler['partij'] ?? '') ?>" maxlength="100" placeholder="bijv. 1" style="width:8em"></td><td><button class="status-opslaan-knop" type="submit" name="actie" value="status_opslaan" hidden></button><button class="w3-button w3-green w3-small mail-knop" type="submit" name="actie" value="toelaten" formnovalidate <?= $speler['status'] !== 'ja' ? 'disabled title="Alleen beschikbaar voor spelers met status ja"' : '' ?>>Toelaten</button><button class="w3-button w3-red w3-small mail-knop" type="submit" name="actie" value="afwijzen" formnovalidate>Afwijzen</button><button class="w3-button w3-green w3-small mail-knop mail-modal-btn" type="button" data-modal="modal-toelating-<?= (int) $speler['id'] ?>" data-type="toelating">Bevestigingsmail</button><button class="w3-button w3-red w3-small mail-knop mail-modal-btn" type="button" data-modal="modal-afwijzing-<?= (int) $speler['id'] ?>" data-type="afwijzing">Afwijzingsmail</button><?php if ($speler['status'] === 'misschien'): ?><button class="w3-button w3-small mail-knop mail-modal-btn" type="button" data-modal="modal-bevestiging-<?= (int) $speler['id'] ?>" data-type="bevestiging" style="background:#6c757d;color:white">Uitnodigingsmail</button><?php endif; ?></td></form></tr><?php endforeach; ?></table></div>

<!-- Mail modals -->
<?php foreach ($spelers as $speler): ?>
<?php $popupToelating = $vulMailTemplate($toelatingsMail, $speler, $gekozenActiviteit); $popupBevestiging = $vulMailTemplate($standaardMail, $speler, $gekozenActiviteit); $popupAfwijzing = $vulMailTemplate($standaardAfwijzingsMail, $speler, $gekozenActiviteit); $popupVrijgekomenPlaatsBezet = $vulMailTemplate($vrijgekomenPlaatsBezetMail, $speler, $gekozenActiviteit); ?>
<div id="modal-toelating-<?= (int) $speler['id'] ?>" class="mail-modal">
    <div class="mail-modal-content">
        <div class="mail-modal-header">
            <h3>Bevestigingsmail voor <?= htmlspecialchars($speler['voornaam'] . ' ' . $speler['achternaam']) ?></h3>
            <button class="mail-modal-close" type="button" title="Sluiten">✕</button>
        </div>
        <div class="mail-modal-body">
            <input class="mail-modal-onderwerp" type="text" value="<?= htmlspecialchars($toelatingsOnderwerp) ?>" placeholder="Onderwerp">
            <textarea class="mail-modal-tekst" id="mail-modal-tekst-toelating-<?= (int) $speler['id'] ?>" placeholder="Mailtekst"><?= htmlspecialchars($popupToelating) ?></textarea>
        </div>
        <div class="mail-modal-footer">
            <button class="mail-modal-submit" type="button" data-type="toelating" data-action="toelaten_met_mail">Bevestigingsmail versturen</button>
            <button class="mail-cancel" type="button">Annuleren</button>
        </div>
    </div>
</div>

<div id="modal-bevestiging-<?= (int) $speler['id'] ?>" class="mail-modal">
  <div class="mail-modal-content">
    <div class="mail-modal-header">
    <h3>Uitnodigingsmail voor <?= htmlspecialchars($speler['voornaam'] . ' ' . $speler['achternaam']) ?></h3>
      <button class="mail-modal-close" type="button" title="Sluiten">✕</button>
    </div>
    <div class="mail-modal-body">
      <input class="mail-modal-onderwerp" type="text" value="<?= htmlspecialchars($standaardOnderwerp) ?>" placeholder="Onderwerp">
    <textarea class="mail-modal-tekst" id="mail-modal-tekst-bevestiging-<?= (int) $speler['id'] ?>" placeholder="Mailtekst"><?= htmlspecialchars($popupBevestiging) ?></textarea>
    </div>
    <div class="mail-modal-footer">
            <button class="mail-modal-submit" type="button" data-type="bevestiging" data-action="uitnodigen">Uitnodiging versturen</button>
      <button class="mail-cancel" type="button">Annuleren</button>
    </div>
  </div>
</div>

<div id="modal-afwijzing-<?= (int) $speler['id'] ?>" class="mail-modal">
  <div class="mail-modal-content">
    <div class="mail-modal-header">
      <h3>Afwijzingsmail voor <?= htmlspecialchars($speler['voornaam'] . ' ' . $speler['achternaam']) ?></h3>
      <button class="mail-modal-close" type="button" title="Sluiten">✕</button>
    </div>
    <div class="mail-modal-body">
      <input class="mail-modal-onderwerp" type="text" value="<?= htmlspecialchars($standaardAfwijzingsOnderwerp) ?>" placeholder="Onderwerp">
    <textarea class="mail-modal-tekst" id="mail-modal-tekst-afwijzing-<?= (int) $speler['id'] ?>" placeholder="Mailtekst"><?= htmlspecialchars($popupAfwijzing) ?></textarea>
    </div>
    <div class="mail-modal-footer">
            <button class="mail-modal-submit" type="button" data-type="afwijzing" data-action="afwijzen_met_mail">Afwijzingsmail versturen</button>
      <button class="mail-cancel" type="button">Annuleren</button>
    </div>
  </div>
</div>
<?php if ($speler['uitnodiging_verstuurd_op'] !== null): ?>
<div id="modal-vrijgekomen-plaats-bezet-<?= (int) $speler['id'] ?>" class="mail-modal">
  <div class="mail-modal-content">
    <div class="mail-modal-header">
      <h3>Mail dat de vrijgekomen plaats alweer bezet is voor <?= htmlspecialchars($speler['voornaam'] . ' ' . $speler['achternaam']) ?></h3>
      <button class="mail-modal-close" type="button" title="Sluiten">✕</button>
    </div>
    <div class="mail-modal-body">
      <input class="mail-modal-onderwerp" type="text" value="<?= htmlspecialchars($vrijgekomenPlaatsBezetOnderwerp) ?>" placeholder="Onderwerp">
      <textarea class="mail-modal-tekst" id="mail-modal-tekst-vrijgekomen-plaats-bezet-<?= (int) $speler['id'] ?>" placeholder="Mailtekst"><?= htmlspecialchars($popupVrijgekomenPlaatsBezet) ?></textarea>
    </div>
    <div class="mail-modal-footer">
      <button class="mail-modal-submit w3-orange" type="button" data-type="vrijgekomen_plaats_bezet" data-action="vrijgekomen_plaats_bezet_met_mail">Niet meer nodig</button>
      <button class="mail-cancel" type="button">Annuleren</button>
    </div>
  </div>
</div>
<?php endif; ?>
<?php endforeach; ?><?php else: ?><p>Er zijn geen toekomstige activiteiten.</p><?php endif; ?></div></body></html>
