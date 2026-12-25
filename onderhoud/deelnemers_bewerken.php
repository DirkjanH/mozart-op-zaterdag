<?php
require_once __DIR__ . '/../includes/inloggen.php';
require_once __DIR__ . '/../connections/MozartopZaterdag.php';
require_once __DIR__ . '/../includes/deelnemer_wijzigingsdatum.php';
require_once __DIR__ . '/../includes/csrf.php';

zorgVoorDeelnemerWijzigingsdatum($pdo);
$csrfToken = csrfTokenOphalen();

$statussen = ['' => '(onbekend)', 'ja' => 'ja', 'nee' => 'nee', 'misschien' => 'misschien'];
$melding = isset($_GET['melding']) ? (string) $_GET['melding'] : '';

if (($_POST['actie'] ?? '') === 'markeer_alle_als_gezien') {
    $ingediendToken = $_POST['csrf_token'] ?? null;
    if (!is_string($ingediendToken) || !hash_equals($csrfToken, $ingediendToken)) {
        http_response_code(403);
        exit('Ongeldige formulieraanvraag. Vernieuw de pagina en probeer opnieuw.');
    }

    $gemarkeerdeIds = array_map('intval', $pdo->query('SELECT deelnemer_id FROM deelnemer_wijzigingen')->fetchAll(PDO::FETCH_COLUMN));
    $aantalGemarkeerd = 0;
    if ($gemarkeerdeIds !== []) {
        $plaatsHouders = implode(',', array_fill(0, count($gemarkeerdeIds), '?'));
        $stmt = $pdo->prepare("DELETE FROM deelnemer_wijzigingen WHERE deelnemer_id IN ($plaatsHouders)");
        $stmt->execute($gemarkeerdeIds);
        $aantalGemarkeerd = $stmt->rowCount();
    }

    header('Location: deelnemers_bewerken.php?melding=' . rawurlencode($aantalGemarkeerd . ' nieuwe of gewijzigde aanmelding(en) als gezien gemarkeerd.'));
    exit;
}

$activiteiten = $pdo->query(
    'SELECT id, datum, plaats FROM activiteiten WHERE datum >= CURDATE() ORDER BY datum'
)->fetchAll(PDO::FETCH_ASSOC);

$instrumenten = $pdo->query("SELECT id, naam FROM instrumenten ORDER BY CASE WHEN LOWER(TRIM(naam)) = 'pauken' THEN COALESCE((SELECT MIN(i2.id) FROM instrumenten i2 WHERE LOWER(TRIM(i2.naam)) LIKE 'trompet%'), id) ELSE id END, CASE WHEN LOWER(TRIM(naam)) = 'pauken' THEN 1 ELSE 0 END, id")->fetchAll(PDO::FETCH_ASSOC);

if (isset($_POST['actie']) && $_POST['actie'] === 'verwijderen') {
    $id = (int) ($_POST['id'] ?? 0);

    if ($id > 0) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM mail_tracking WHERE deelnemer_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM activiteit_deelnemers WHERE deelnemer_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM deelnemer_instrumenten WHERE deelnemer_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM deelnemer_wijzigingen WHERE deelnemer_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM deelnemers WHERE id = ?')->execute([$id]);
            $pdo->commit();
            $melding = 'Deelnemer volledig verwijderd.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}

// Toevoegen of bewerken van een deelnemer, met instrumenten en beschikbaarheid in dezelfde submit.
if (isset($_POST['actie']) && $_POST['actie'] === 'opslaan') {
    $voornaam = trim($_POST['voornaam'] ?? '');
    $achternaam = trim($_POST['achternaam'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $telefoon = trim($_POST['telefoon'] ?? '');
    $telefoon = $telefoon === '' ? null : $telefoon;
    $plaats = trim($_POST['plaats'] ?? '');
    $plaats = $plaats === '' ? null : $plaats;
    $instrument_ids = array_map('intval', $_POST['instrumenten'] ?? []);
    $voorkeuren = trim($_POST['voorkeuren'] ?? '');
    $voorkeuren = $voorkeuren === '' ? null : $voorkeuren;
    $id = (int) ($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT 1 FROM deelnemers WHERE email = ? AND id <> ? LIMIT 1');
    $stmt->execute([$email, $id]);
    $emailInGebruik = (bool) $stmt->fetchColumn();

    if ($voornaam === '' || $achternaam === '' || $email === '') {
        $melding = 'Voornaam, achternaam en e-mail zijn verplicht.';
    } elseif ($emailInGebruik) {
        $melding = 'Dit e-mailadres is al in gebruik bij een andere deelnemer.';
    } else {
        if ($id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE deelnemers SET voornaam = ?, achternaam = ?, email = ?, telefoon = ?, plaats = ?, laatst_gewijzigd_op = NOW() WHERE id = ?'
            );
            $stmt->execute([$voornaam, $achternaam, $email, $telefoon, $plaats, $id]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO deelnemers (voornaam, achternaam, email, telefoon, plaats, laatst_gewijzigd_op) VALUES (?, ?, ?, ?, ?, NOW())'
            );
            $stmt->execute([$voornaam, $achternaam, $email, $telefoon, $plaats]);
            $id = $pdo->lastInsertId();
        }
        $pdo->prepare('DELETE FROM deelnemer_wijzigingen WHERE deelnemer_id = ?')->execute([$id]);

        // Instrumenten: bestaande koppelingen vervangen door de nu aangevinkte selectie.
        // Dezelfde voorkeurstekst geldt voor alle aangevinkte instrumenten van deze deelnemer.
        $pdo->prepare('DELETE FROM deelnemer_instrumenten WHERE deelnemer_id = ?')->execute([$id]);
        if ($instrument_ids !== []) {
            $stmt = $pdo->prepare('INSERT INTO deelnemer_instrumenten (deelnemer_id, instrument_id, voorkeuren) VALUES (?, ?, ?)');
            foreach ($instrument_ids as $instrument_id) {
                $stmt->execute([$id, $instrument_id, $voorkeuren]);
            }
        }

        // Beschikbaarheid per komende activiteit; leeg = geen opgave (rij wordt verwijderd).
        foreach ($activiteiten as $activiteit) {
            $veld = 'status_' . $activiteit['id'];
            $status = $_POST[$veld] ?? '';
            $stmt = $pdo->prepare('SELECT status FROM activiteit_deelnemers WHERE activiteit_id = ? AND deelnemer_id = ?');
            $stmt->execute([$activiteit['id'], $id]);
            $oudeStatus = $stmt->fetchColumn();
            if ($status === '') {
                $pdo->prepare('DELETE FROM activiteit_deelnemers WHERE activiteit_id = ? AND deelnemer_id = ?')
                    ->execute([$activiteit['id'], $id]);
            } else {
                $pdo->prepare(
                    "INSERT INTO activiteit_deelnemers (activiteit_id, deelnemer_id, status, beschikbaar_sinds)
                     VALUES (?, ?, ?, CASE WHEN ? IN ('ja', 'misschien') THEN CURRENT_TIMESTAMP ELSE NULL END)
                     ON DUPLICATE KEY UPDATE beschikbaar_sinds = CASE
                         WHEN VALUES(status) = 'nee' THEN NULL
                         WHEN status = 'nee' THEN CURRENT_TIMESTAMP
                         ELSE beschikbaar_sinds END,
                     status = VALUES(status)"
                )->execute([$activiteit['id'], $id, $status, $status]);
            }
            if (($oudeStatus === false ? '' : $oudeStatus) !== $status) {
                $pdo->prepare('UPDATE deelnemers SET beschikbaarheid_gewijzigd_op = CURRENT_TIMESTAMP WHERE id = ?')->execute([$id]);
            }
        }

        $melding = 'Deelnemer opgeslagen.';
    }
}

$deelnemers = $pdo->query('SELECT * FROM deelnemers ORDER BY achternaam, voornaam')->fetchAll(PDO::FETCH_ASSOC);
$gemarkeerdeDeelnemerIds = array_map('intval', $pdo->query('SELECT deelnemer_id FROM deelnemer_wijzigingen')->fetchAll(PDO::FETCH_COLUMN));
$aantalNieuweGewijzigdeDeelnemers = count($gemarkeerdeDeelnemerIds);

// Per deelnemer de gekoppelde instrumenten, voorkeurstekst en beschikbaarheid alvast opzoeken.
$instrumentenPerDeelnemer = [];
$voorkeurenPerDeelnemer = [];
foreach ($pdo->query('SELECT deelnemer_id, instrument_id, voorkeuren FROM deelnemer_instrumenten') as $rij) {
    $instrumentenPerDeelnemer[$rij['deelnemer_id']][] = (int) $rij['instrument_id'];
    // Eén voorkeursveld per deelnemer in de UI; pak de eerste niet-lege waarde als die er is.
    if (!isset($voorkeurenPerDeelnemer[$rij['deelnemer_id']]) && $rij['voorkeuren'] !== null) {
        $voorkeurenPerDeelnemer[$rij['deelnemer_id']] = $rij['voorkeuren'];
    }
}
$statusPerDeelnemer = [];
foreach ($pdo->query('SELECT activiteit_id, deelnemer_id, status FROM activiteit_deelnemers') as $rij) {
    $statusPerDeelnemer[$rij['deelnemer_id']][$rij['activiteit_id']] = $rij['status'];
}
$instrumentNaamPerId = array_column($instrumenten, 'naam', 'id');
$zoekTekstPerDeelnemer = [];
foreach ($deelnemers as $deelnemer) {
    $instrumentNamen = [];
    foreach ($instrumentenPerDeelnemer[$deelnemer['id']] ?? [] as $instrumentId) {
        $instrumentNamen[] = $instrumentNaamPerId[$instrumentId] ?? '';
    }
    $zoekTekstPerDeelnemer[$deelnemer['id']] = implode(' ', array_merge(
        [$deelnemer['voornaam'], $deelnemer['achternaam']],
        $instrumentNamen
    ));
}
$instrumentFamilies = [
    'strijkers' => ['viool', 'altviool', 'cello', 'contrabas'],
    'houtblazers' => ['dwarsfluit', 'piccolo', 'hobo', 'engelse hoorn', 'klarinet', 'basklarinet', 'fagot', 'contrafagot'],
    'koperblazers' => ['trompet', 'hoorn', 'trombone', 'tuba'],
];
$deelnemerTellingen = ['strijkers' => 0, 'houtblazers' => 0, 'koperblazers' => 0, 'overig' => 0];
$familiesPerDeelnemer = [];
foreach ($deelnemers as $deelnemer) {
    $familiesVanDeelnemer = [];
    foreach ($instrumentenPerDeelnemer[$deelnemer['id']] ?? [] as $instrumentId) {
        $instrumentNaam = strtolower(trim($instrumentNaamPerId[$instrumentId] ?? ''));
        foreach ($instrumentFamilies as $familie => $instrumentNamen) {
            if (in_array($instrumentNaam, $instrumentNamen, true)) {
                $familiesVanDeelnemer[$familie] = true;
            }
        }
    }
    if ($familiesVanDeelnemer === []) {
        $deelnemerTellingen['overig']++;
        $familiesPerDeelnemer[$deelnemer['id']] = ['overig'];
    } else {
        foreach (array_keys($familiesVanDeelnemer) as $familie) {
            $deelnemerTellingen[$familie]++;
        }
        $familiesPerDeelnemer[$deelnemer['id']] = array_keys($familiesVanDeelnemer);
    }
    if (in_array((int) $deelnemer['id'], $gemarkeerdeDeelnemerIds, true)) {
        $familiesPerDeelnemer[$deelnemer['id']][] = 'nieuw_gewijzigd';
    }
}
?>
<!DOCTYPE html>
<html lang="nl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Deelnemers bewerken</title>
    <meta http-equiv="refresh" content="60">
    <link href="/css/moz.css" rel="stylesheet" type="text/css">
    <style>
        .tabel-scroll {
            max-height: 75vh;
            overflow: auto;
        }

        .tabel-scroll th {
            position: sticky;
            top: 0;
            z-index: 2;
            background: white;
        }

        .tabel-scroll td:first-child,
        .tabel-scroll th:first-child {
            position: sticky;
            left: 0;
            z-index: 1;
            background: white;
        }

        .tabel-scroll th:first-child {
            z-index: 3;
        }

        .naam-velden {
            display: flex;
            gap: 0.25em;
        }

        .naam-niet-op-hoogte,
        .naam-niet-op-hoogte input {
            color: #d00;
        }

            .actie-knop {
                border-radius: 50%;
                width: 2.2em;
                height: 2.2em;
                padding: 0;
                margin: 0.1em;
                font-size: 1.1em;
                line-height: 2.2em;
                text-align: center;
            }

            .actie-kolom {
                width: 7.5em;
                white-space: nowrap;
            }

        .kolom-details[hidden] {
            display: none !important;
        }

        .mobiel-lijst {
            display: none;
        }

        .deelnemer-kaart {
            border: 1px solid #ccc;
            border-radius: 6px;
            margin-bottom: 0.5em;
            padding: 0.5em 0.75em;
            background: white;
        }

        .deelnemer-kaart summary {
            font-weight: bold;
            cursor: pointer;
            padding: 0.4em 0;
        }

        .deelnemer-kaart form {
            display: flex;
            flex-direction: column;
            gap: 0.6em;
            margin-top: 0.5em;
        }

        .deelnemer-kaart label {
            display: flex;
            flex-direction: column;
            gap: 0.2em;
            font-size: 0.85em;
        }

        .kaart-knoppen {
            display: flex;
            gap: 0.5em;
        }

        .categorie-knoppen {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5em;
        }

        .markeer-gezien-form {
            display: flex;
            align-items: center;
            margin: 0;
        }

        .categorie-knop[aria-pressed="true"] {
            font-weight: bold;
            box-shadow: inset 0 -3px 0 currentColor;
        }

        @media (max-width: 600px) {
            body {
                margin: 0;
            }

            .w3-content.w3-panel {
                width: 100%;
                max-width: none !important;
                margin: 0;
                box-sizing: border-box;
            }

            .tabel-scroll {
                display: none;
            }

            .mobiel-lijst {
                display: block;
            }

            .deelnemer-kaart {
                margin-left: 0;
                margin-right: 0;
                border-left: 0;
                border-right: 0;
                border-radius: 0;
            }

            .deelnemer-kaart form {
                align-items: stretch;
            }

            .deelnemer-kaart input,
            .deelnemer-kaart select {
                box-sizing: border-box;
                width: 100%;
            }

            #details-knop {
                display: none;
            }
        }
    </style>
    <script>
        function toggleDetails() {
            var details = document.querySelectorAll('.kolom-details');
            var tonen = details.length > 0 && details[0].hidden;
            details.forEach(function (kolom) {
                kolom.hidden = !tonen;
            });
            document.querySelector('#details-knop').textContent = tonen
                ? 'E-mail / telefoon / plaats / voorkeur verbergen'
                : 'E-mail / telefoon / plaats / voorkeur tonen';
        }

        function bevestigVerwijderen(event) {
            if (event.submitter && event.submitter.value === 'verwijderen') {
                return confirm('Weet je zeker dat je deze deelnemer helemaal wilt verwijderen?');
            }

            if (event.submitter && event.submitter.value === 'bevestiging_mail') {
                return confirm('De opgeslagen inschrijving per e-mail bevestigen aan de deelnemer, met info@mozartopzaterdag.nl in cc?');
            }

            return true;
        }

        var filterSleutel = 'onderhoud-filter-' + window.location.pathname;
        var zoekSleutel = 'onderhoud-zoek-' + window.location.pathname;
        var actieveCategorie = 'alles';
        var actieveZoekterm = '';

        function pasFiltersToe() {
            document.querySelectorAll('[data-families]').forEach(function (element) {
                var families = element.getAttribute('data-families').split(' ');
                var pastBijCategorie = actieveCategorie === 'alles' || families.indexOf(actieveCategorie) !== -1;
                var zoekTekst = element.getAttribute('data-search').toLocaleLowerCase('nl');
                var pastBijZoekterm = zoekTekst.indexOf(actieveZoekterm) !== -1;
                element.style.display = pastBijCategorie && pastBijZoekterm ? '' : 'none';
            });
        }

        function filterDeelnemers(keuze, knop) {
            actieveCategorie = keuze;
            document.querySelectorAll('.categorie-knop').forEach(function (element) {
                element.setAttribute('aria-pressed', element === knop ? 'true' : 'false');
            });
            localStorage.setItem(filterSleutel, keuze);
            pasFiltersToe();
        }

        function zoekDeelnemers(zoekterm) {
            actieveZoekterm = zoekterm.trim().toLocaleLowerCase('nl');
            if (actieveZoekterm === '') {
                localStorage.removeItem(zoekSleutel);
            } else {
                localStorage.setItem(zoekSleutel, zoekterm.trim());
            }
            pasFiltersToe();
        }

        // Onthoud de scrollpositie zodat je na opslaan/verwijderen terugkomt waar je bezig was.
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

        // Herstel de laatst gekozen filters, ook na een pagina-herlaad.
        document.addEventListener('DOMContentLoaded', function () {
            var opgeslagenKeuze = localStorage.getItem(filterSleutel);
            if (opgeslagenKeuze) {
                var knop = document.querySelector('.categorie-knop[data-keuze="' + opgeslagenKeuze + '"]');
                if (knop) {
                    filterDeelnemers(opgeslagenKeuze, knop);
                }
            }

            var opgeslagenZoekterm = localStorage.getItem(zoekSleutel);
            if (opgeslagenZoekterm !== null) {
                var zoekveld = document.querySelector('#deelnemer-zoeken');
                zoekveld.value = opgeslagenZoekterm;
                zoekDeelnemers(opgeslagenZoekterm);
            }
        });
    </script>
</head>

<body>
    <div class="w3-content w3-mobile w3-white w3-panel" style="max-width:1400px;">
        <h3>Deelnemers bewerken</h3>
        <?php if ($melding !== ''): ?>
            <p class="w3-panel w3-pale-green w3-leftbar w3-border-green"><?= htmlspecialchars($melding) ?></p>
        <?php endif; ?>

        <div class="categorie-knoppen" aria-label="Deelnemers filteren">
            <button class="w3-button w3-border categorie-knop" type="button" data-keuze="alles" aria-pressed="true" onclick="filterDeelnemers('alles', this)"><strong><?= count($deelnemers) ?> deelnemers</strong></button>
            <button class="w3-button w3-border categorie-knop" type="button" data-keuze="nieuw_gewijzigd" aria-pressed="false" onclick="filterDeelnemers('nieuw_gewijzigd', this)">&#9752; Nieuw/gewijzigd: <?= $aantalNieuweGewijzigdeDeelnemers ?></button>
            <?php if ($aantalNieuweGewijzigdeDeelnemers > 0): ?>
                <form method="post" class="markeer-gezien-form" onsubmit="return confirm('Alle <?= $aantalNieuweGewijzigdeDeelnemers ?> nieuwe of gewijzigde aanmelding(en) als gezien markeren? De klavertjes en de filter Nieuw/gewijzigd worden hiermee leeggemaakt.')">
                    <input type="hidden" name="actie" value="markeer_alle_als_gezien">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <button class="w3-button w3-orange w3-small" type="submit">Markeer als gezien (<?= $aantalNieuweGewijzigdeDeelnemers ?>)</button>
                </form>
            <?php endif; ?>
            <button class="w3-button w3-border categorie-knop" type="button" data-keuze="strijkers" aria-pressed="false" onclick="filterDeelnemers('strijkers', this)">Strijkers: <?= $deelnemerTellingen['strijkers'] ?></button>
            <button class="w3-button w3-border categorie-knop" type="button" data-keuze="houtblazers" aria-pressed="false" onclick="filterDeelnemers('houtblazers', this)">Houtblazers: <?= $deelnemerTellingen['houtblazers'] ?></button>
            <button class="w3-button w3-border categorie-knop" type="button" data-keuze="koperblazers" aria-pressed="false" onclick="filterDeelnemers('koperblazers', this)">Koperblazers: <?= $deelnemerTellingen['koperblazers'] ?></button>
            <button class="w3-button w3-border categorie-knop" type="button" data-keuze="overig" aria-pressed="false" onclick="filterDeelnemers('overig', this)">Overig: <?= $deelnemerTellingen['overig'] ?></button>
        </div>

        <div class="form-group">
            <label for="deelnemer-zoeken">Zoek op (deel van) naam of instrument</label>
            <input class="w3-input" type="search" id="deelnemer-zoeken" oninput="zoekDeelnemers(this.value)" placeholder="Bijvoorbeeld: Anna, viool of trompet">
        </div>

        <button id="details-knop" type="button" class="w3-button w3-blue w3-margin-bottom" onclick="toggleDetails()">E-mail / telefoon / plaats / voorkeur tonen</button>

        <div class="tabel-scroll">
            <table class="w3-table w3-bordered w3-striped w3-small">
                <tr>
                    <th>Naam</th>
                    <th class="kolom-details" hidden>E-mail</th>
                    <th class="kolom-details" hidden>Telefoon</th>
                    <th class="kolom-details" hidden>Plaats</th>
                    <th>Instrumenten</th>
                    <th class="kolom-details" hidden>Voorkeur</th>
                    <?php foreach ($activiteiten as $activiteit): ?>
                        <th><?= htmlspecialchars(date('d-m-Y', strtotime($activiteit['datum']))) ?></th>
                    <?php endforeach; ?>
                        <th class="actie-kolom"></th>
                </tr>
                <?php foreach ($deelnemers as $deelnemer): ?>
                    <?php $gekozenInstrumenten = $instrumentenPerDeelnemer[$deelnemer['id']] ?? []; ?>
                    <form method="post" onsubmit="return bevestigVerwijderen(event);">
                        <input type="hidden" name="id" value="<?= (int) $deelnemer['id'] ?>">
                        <tr data-families="<?= htmlspecialchars(implode(' ', $familiesPerDeelnemer[$deelnemer['id']])) ?>" data-search="<?= htmlspecialchars($zoekTekstPerDeelnemer[$deelnemer['id']], ENT_QUOTES, 'UTF-8') ?>">
                            <td style="min-width:20em;">
                                <div class="naam-velden<?= (int) ($deelnemer['op_de_hoogte_houden'] ?? 1) === 0 ? ' naam-niet-op-hoogte' : '' ?>">
                                    <a href="deelnemer_bewerken.php?id=<?= (int) $deelnemer['id'] ?>" title="Alle gegevens van deze deelnemer bekijken en bewerken" style="align-self:center;">&#128100;</a>
                                    <input class="w3-input" type="text" name="voornaam" value="<?= htmlspecialchars($deelnemer['voornaam']) ?>" placeholder="Voornaam" required>
                                    <input class="w3-input" type="text" name="achternaam" value="<?= htmlspecialchars($deelnemer['achternaam']) ?>" placeholder="Achternaam" required>
                                    <?php if (in_array((int) $deelnemer['id'], $gemarkeerdeDeelnemerIds, true)): ?><span class="nieuwe-deelnemer-markering" title="Nieuwe of gewijzigde aanmelding; verdwijnt na opslaan" aria-label="Nieuwe of gewijzigde aanmelding" style="color:#198754;font-size:1.3em;line-height:1">&#9752;</span><?php endif; ?>
                                </div>
                            </td>
                            <td class="kolom-details" hidden><input class="w3-input" type="email" name="email" value="<?= htmlspecialchars($deelnemer['email']) ?>" style="min-width:14em;" required></td>
                            <td class="kolom-details" hidden><input class="w3-input" type="text" name="telefoon" value="<?= htmlspecialchars($deelnemer['telefoon'] ?? '') ?>" style="width:9em;"></td>
                            <td class="kolom-details" hidden><input class="w3-input" type="text" name="plaats" value="<?= htmlspecialchars($deelnemer['plaats'] ?? '') ?>" style="width:10em;"></td>
                            <td>
                                <select class="w3-select" name="instrumenten[]" multiple size="1" style="min-width:12em;">
                                    <?php foreach ($instrumenten as $instrument): ?>
                                        <option value="<?= (int) $instrument['id'] ?>" <?= in_array((int) $instrument['id'], $gekozenInstrumenten, true) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($instrument['naam']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td class="kolom-details" hidden><input class="w3-input" type="text" name="voorkeuren" value="<?= htmlspecialchars($voorkeurenPerDeelnemer[$deelnemer['id']] ?? '') ?>" style="min-width:12em;"></td>
                            <?php foreach ($activiteiten as $activiteit): ?>
                                <td>
                                    <select class="w3-select" name="status_<?= (int) $activiteit['id'] ?>">
                                        <?php foreach ($statussen as $waarde => $label): ?>
                                            <option value="<?= $waarde ?>" <?= ($statusPerDeelnemer[$deelnemer['id']][$activiteit['id']] ?? '') === $waarde ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($label) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                            <?php endforeach; ?>
                                <td class="actie-kolom">
                                <button class="w3-button w3-blue actie-knop" type="submit" name="actie" value="opslaan" title="Deelnemer opslaan" aria-label="Deelnemer opslaan">&#10003;</button>
                                    <button class="w3-button w3-red actie-knop" type="submit" name="actie" value="verwijderen" formnovalidate title="Deelnemer verwijderen" aria-label="Deelnemer verwijderen">&#10005;</button>
                                <button class="w3-button w3-green actie-knop" type="submit" name="actie" value="bevestiging_mail" formaction="deelnemer_bewerken.php" title="Bevestigingsmail aan deelnemer sturen (cc aan info)" aria-label="Bevestigingsmail aan deelnemer sturen met info in cc">&#9993;</button>
                                </td>
                        </tr>
                    </form>
                <?php endforeach; ?>

                <form method="post">
                    <input type="hidden" name="actie" value="opslaan">
                    <tr>
                        <td style="min-width:20em;">
                            <div class="naam-velden">
                                <input class="w3-input" type="text" name="voornaam" placeholder="Voornaam" required>
                                <input class="w3-input" type="text" name="achternaam" placeholder="Achternaam" required>
                            </div>
                        </td>
                        <td class="kolom-details" hidden><input class="w3-input" type="email" name="email" style="min-width:14em;" required></td>
                        <td class="kolom-details" hidden><input class="w3-input" type="text" name="telefoon" style="width:9em;"></td>
                        <td class="kolom-details" hidden><input class="w3-input" type="text" name="plaats" style="width:10em;"></td>
                        <td>
                            <select class="w3-select" name="instrumenten[]" multiple size="1" style="min-width:12em;">
                                <?php foreach ($instrumenten as $instrument): ?>
                                    <option value="<?= (int) $instrument['id'] ?>"><?= htmlspecialchars($instrument['naam']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td class="kolom-details" hidden><input class="w3-input" type="text" name="voorkeuren" style="min-width:12em;"></td>
                        <?php foreach ($activiteiten as $activiteit): ?>
                            <td>
                                <select class="w3-select" name="status_<?= (int) $activiteit['id'] ?>">
                                    <?php foreach ($statussen as $waarde => $label): ?>
                                        <option value="<?= $waarde ?>"><?= htmlspecialchars($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        <?php endforeach; ?>
                            <td class="actie-kolom"><button class="w3-button w3-blue actie-knop" type="submit" title="Deelnemer toevoegen" aria-label="Deelnemer toevoegen">&#10003;</button></td>
                    </tr>
                </form>
            </table>
        </div>

        <div class="mobiel-lijst">
            <?php foreach ($deelnemers as $deelnemer): ?>
                <?php $gekozenInstrumenten = $instrumentenPerDeelnemer[$deelnemer['id']] ?? []; ?>
                <details class="deelnemer-kaart" data-families="<?= htmlspecialchars(implode(' ', $familiesPerDeelnemer[$deelnemer['id']])) ?>" data-search="<?= htmlspecialchars($zoekTekstPerDeelnemer[$deelnemer['id']], ENT_QUOTES, 'UTF-8') ?>">
                    <summary>
                        <span class="<?= (int) ($deelnemer['op_de_hoogte_houden'] ?? 1) === 0 ? 'naam-niet-op-hoogte' : '' ?>"><?= htmlspecialchars($deelnemer['voornaam'] . ' ' . $deelnemer['achternaam']) ?></span>
                        <?php if (in_array((int) $deelnemer['id'], $gemarkeerdeDeelnemerIds, true)): ?><span class="nieuwe-deelnemer-markering" title="Nieuwe of gewijzigde aanmelding; verdwijnt na opslaan" aria-label="Nieuwe of gewijzigde aanmelding" style="color:#198754;">&#9752;</span><?php endif; ?>
                        <a href="deelnemer_bewerken.php?id=<?= (int) $deelnemer['id'] ?>" title="Alle gegevens bekijken en bewerken">&#128100;</a>
                    </summary>
                    <form method="post" onsubmit="return bevestigVerwijderen(event);">
                        <input type="hidden" name="id" value="<?= (int) $deelnemer['id'] ?>">
                        <label>Voornaam <input class="w3-input" type="text" name="voornaam" value="<?= htmlspecialchars($deelnemer['voornaam']) ?>" required></label>
                        <label>Achternaam <input class="w3-input" type="text" name="achternaam" value="<?= htmlspecialchars($deelnemer['achternaam']) ?>" required></label>
                        <label>E-mail <input class="w3-input" type="email" name="email" value="<?= htmlspecialchars($deelnemer['email']) ?>" required></label>
                        <label>Telefoon <input class="w3-input" type="text" name="telefoon" value="<?= htmlspecialchars($deelnemer['telefoon'] ?? '') ?>"></label>
                        <label>Plaats <input class="w3-input" type="text" name="plaats" value="<?= htmlspecialchars($deelnemer['plaats'] ?? '') ?>"></label>
                        <label>Instrumenten
                            <select class="w3-select" name="instrumenten[]" multiple size="6">
                                <?php foreach ($instrumenten as $instrument): ?>
                                    <option value="<?= (int) $instrument['id'] ?>" <?= in_array((int) $instrument['id'], $gekozenInstrumenten, true) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($instrument['naam']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Voorkeur <input class="w3-input" type="text" name="voorkeuren" value="<?= htmlspecialchars($voorkeurenPerDeelnemer[$deelnemer['id']] ?? '') ?>"></label>
                        <?php foreach ($activiteiten as $activiteit): ?>
                            <label><?= htmlspecialchars(date('d-m-Y', strtotime($activiteit['datum']))) ?>
                                <select class="w3-select" name="status_<?= (int) $activiteit['id'] ?>">
                                    <?php foreach ($statussen as $waarde => $label): ?>
                                        <option value="<?= $waarde ?>" <?= ($statusPerDeelnemer[$deelnemer['id']][$activiteit['id']] ?? '') === $waarde ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endforeach; ?>
                        <div class="kaart-knoppen">
                            <button class="w3-button w3-blue" type="submit" name="actie" value="opslaan" title="Deelnemer opslaan">Opslaan</button>
                            <button class="w3-button w3-red" type="submit" name="actie" value="verwijderen" formnovalidate title="Deelnemer verwijderen">Verwijderen</button>
                            <button class="w3-button w3-green" type="submit" name="actie" value="bevestiging_mail" formaction="deelnemer_bewerken.php" title="Bevestigingsmail aan deelnemer sturen (cc aan info)">Bevestiging mailen</button>
                        </div>
                    </form>
                </details>
            <?php endforeach; ?>

            <details class="deelnemer-kaart">
                <summary>Nieuwe deelnemer toevoegen</summary>
                <form method="post">
                    <input type="hidden" name="actie" value="opslaan">
                    <label>Voornaam <input class="w3-input" type="text" name="voornaam" required></label>
                    <label>Achternaam <input class="w3-input" type="text" name="achternaam" required></label>
                    <label>E-mail <input class="w3-input" type="email" name="email" required></label>
                    <label>Telefoon <input class="w3-input" type="text" name="telefoon"></label>
                    <label>Plaats <input class="w3-input" type="text" name="plaats"></label>
                    <label>Instrumenten
                        <select class="w3-select" name="instrumenten[]" multiple size="6">
                            <?php foreach ($instrumenten as $instrument): ?>
                                <option value="<?= (int) $instrument['id'] ?>"><?= htmlspecialchars($instrument['naam']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Voorkeur <input class="w3-input" type="text" name="voorkeuren"></label>
                    <?php foreach ($activiteiten as $activiteit): ?>
                        <label><?= htmlspecialchars(date('d-m-Y', strtotime($activiteit['datum']))) ?>
                            <select class="w3-select" name="status_<?= (int) $activiteit['id'] ?>">
                                <?php foreach ($statussen as $waarde => $label): ?>
                                    <option value="<?= $waarde ?>"><?= htmlspecialchars($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endforeach; ?>
                    <button class="w3-button w3-blue" type="submit">Toevoegen</button>
                </form>
            </details>
        </div>
    </div>
</body>

</html>
