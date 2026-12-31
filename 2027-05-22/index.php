<?php require_once __DIR__ . '/../includes/inloggen.php'; ?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pianoconcert nr. 12 (KV 414) voor 0201-2000-str, met Wouter van Belle, piano</title>
    <link href="/css/moz.css" rel="stylesheet" type="text/css">
    <style>
        .partijen-kolommen { column-count: 2; }
        @media (max-width: 600px) { .partijen-kolommen { column-count: 1; } }
    </style>
</head>
<body>
    <div class="w3-content w3-white w3-panel" style="padding-bottom: 3em;">
        <?php require_once '../navigatie.htm'; ?>
        <h3>Mozart op Zaterdag op 22 mei 2027:</h3>
        <h1>Pianoconcert nr. 12 (KV 414) voor 0201-2000-str, met Wouter van Belle, piano</h1>
        <p><small>Versie 1, gegenereerd op 24-12-2026 15:28</small></p>
        <div>
<p>Zin om op &eacute;&eacute;n ochtend een parel uit Mozarts Weense periode in te studeren en direct uit te voeren? Op <strong>zaterdag 22 mei<!--TgQPHd||||[]--></strong> duiken we bij <em>Mozart op Zaterdag<!--TgQPHd||||[]--></em> onder leiding van dirigent Dirkjan Horringa in het elegante <strong>Pianoconcert nr. 12 in A majeur (KV 414)<!--TgQPHd||||[]--></strong>, met pianist <strong>Wouter van Belle<!--TgQPHd||||[]--></strong> als solist. Mozart schreef dit werk in het najaar van 1782 als een van zijn allereerste concerten voor het Weense publiek. Het concert ademt een intieme, zangerige sfeer: vol verfijnde melodie&euml;n, een ontroerend langzaam deel (waarin Mozart een thema van zijn overleden mentor Johann Christian Bach verwerkte) en een lichtvoetige, speelse finale.<!--TgQPHd||||[]--></p>

<p>Voor zowel gevorderde amateurs als professionals is dit een geweldig werk om te spelen. De transparante bezetting met twee hobo&rsquo;s, een fagot, twee hoorns en strijkers zorgt voor een warm, kamermuzikaal karakter waarin elke stem uitstekend tot zijn recht komt. Het begeleiden van de piano vraagt om souplesse, transparantie en scherp samenspel &mdash; een prachtige kans om samen op hoog niveau muziek te maken.</p>
        </div>
        <h3>Partijen</h3>
        <p>Er zijn nog geen PDF-partijen in deze map.</p>
        <h2>Bezetting</h2>
        <?php
        require_once '../connections/MozartopZaterdag.php';
        require_once '../includes/bezetting.inc.php';
        $stmt = $pdo->prepare('SELECT gewenste_bezetting FROM activiteiten WHERE id = ?');
        $stmt->execute([8]);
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
        $stmt->execute([8]);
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
        </table>    </div>
</body>
</html>
