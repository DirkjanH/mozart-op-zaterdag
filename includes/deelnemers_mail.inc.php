<?php

require_once __DIR__ . '/bezetting.inc.php';

function mailHalfjaren(DateTimeImmutable $vandaag): array
{
    $jaar = (int) $vandaag->format('Y');
    $halfjaren = [
        'plaatsing_' . $jaar . '_1' => [
            'label' => 'Plaatsingen 1e helft ' . $jaar,
            'start' => $jaar . '-01-01',
            'einde' => $jaar . '-07-01',
            'alle_activiteiten' => true,
        ],
        'plaatsing_' . $jaar . '_2' => [
            'label' => 'Plaatsingen 2e helft ' . $jaar,
            'start' => $jaar . '-07-01',
            'einde' => ($jaar + 1) . '-01-01',
        ],
    ];
    if ((int) $vandaag->format('n') >= 10) {
        $volgendJaar = $jaar + 1;
        $halfjaren['plaatsing_' . $volgendJaar . '_1'] = [
            'label' => 'Plaatsingen 1e helft ' . $volgendJaar,
            'start' => $volgendJaar . '-01-01',
            'einde' => $volgendJaar . '-07-01',
            'alle_activiteiten' => true,
        ];
    }
    return $halfjaren;
}

function nederlandseDatumZonderJaar(string $datum): string
{
    $datumObject = new DateTimeImmutable($datum);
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

    return $datumObject->format('j') . ' ' . $maanden[(int) $datumObject->format('n')];
}

function laadHalfjaarMailDeelnemers(PDO $pdo, array $periode): array
{
    $stmt = $pdo->prepare(
        "SELECT d.id, d.voornaam, d.achternaam, d.email, a.id AS activiteit_id,
                a.datum, a.plaats, a.omschrijving, a.gewenste_bezetting,
                ad.status, ad.toegelaten, ad.partij, i.naam AS instrument
         FROM deelnemers d
         JOIN (
             SELECT DISTINCT beschikbaar.deelnemer_id
             FROM activiteit_deelnemers beschikbaar
             JOIN activiteiten activiteit ON activiteit.id = beschikbaar.activiteit_id
             WHERE beschikbaar.status IN ('ja', 'misschien')
               AND activiteit.datum >= ? AND activiteit.datum < ?
         ) ontvangers ON ontvangers.deelnemer_id = d.id
         JOIN activiteiten a ON a.datum >= ? AND a.datum < ?
         LEFT JOIN activiteit_deelnemers ad ON ad.deelnemer_id = d.id AND ad.activiteit_id = a.id
         LEFT JOIN instrumenten i ON i.id = ad.instrument_id"
        . (empty($periode['alle_activiteiten']) ? " WHERE ad.status IN ('ja', 'misschien')" : '')
        . ' ORDER BY d.achternaam, d.voornaam, d.id, a.datum, a.id'
    );
    $stmt->execute([$periode['start'], $periode['einde'], $periode['start'], $periode['einde']]);
    $rijen = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $heeftMisschien = array_filter($rijen, static fn (array $rij): bool => $rij['status'] === 'misschien') !== [];
    $bezetteStemgroepen = [];
    $profielInstrumenten = [];
    if ($heeftMisschien) {
        $stmt = $pdo->prepare(
            "SELECT ad.activiteit_id, ad.partij, i.naam AS instrument
             FROM activiteit_deelnemers ad
             JOIN activiteiten a ON a.id = ad.activiteit_id
             LEFT JOIN instrumenten i ON i.id = ad.instrument_id
             WHERE a.datum >= ? AND a.datum < ? AND ad.toegelaten = 1 AND ad.status <> 'nee'"
        );
        $stmt->execute([$periode['start'], $periode['einde']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $speler) {
            $stemgroep = bepaalStemgroep((string) ($speler['instrument'] ?? ''), (string) ($speler['partij'] ?? ''));
            $activiteitId = (int) $speler['activiteit_id'];
            $bezetteStemgroepen[$activiteitId][$stemgroep] = ($bezetteStemgroepen[$activiteitId][$stemgroep] ?? 0) + 1;
        }

        $stmt = $pdo->prepare(
            "SELECT DISTINCT di.deelnemer_id, i.naam
             FROM deelnemer_instrumenten di
             JOIN instrumenten i ON i.id = di.instrument_id
             JOIN activiteit_deelnemers ad ON ad.deelnemer_id = di.deelnemer_id
             JOIN activiteiten a ON a.id = ad.activiteit_id
             WHERE a.datum >= ? AND a.datum < ? AND ad.status = 'misschien' AND ad.instrument_id IS NULL"
        );
        $stmt->execute([$periode['start'], $periode['einde']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $instrument) {
            $profielInstrumenten[(int) $instrument['deelnemer_id']][] = $instrument['naam'];
        }
    }

    $vacaturesPerActiviteit = [];
    $deelnemers = [];
    foreach ($rijen as $rij) {
        $id = (int) $rij['id'];
        if ($rij['status'] === 'misschien') {
            $instrumenten = $rij['instrument'] !== null && trim($rij['instrument']) !== ''
                ? [$rij['instrument']]
                : ($profielInstrumenten[$id] ?? []);
            if ($instrumenten !== []) {
                $activiteitId = (int) $rij['activiteit_id'];
                if (!array_key_exists($activiteitId, $vacaturesPerActiviteit)) {
                    $gewenst = ontleedGewensteBezetting((string) ($rij['gewenste_bezetting'] ?? ''));
                    if ($gewenst === null) {
                        throw new UnexpectedValueException(
                            'Ongeldige gewenste bezetting voor activiteit ' . $rij['datum']
                            . '; gebruik bijvoorbeeld 0201-0200-timp-66442.'
                        );
                    }
                    $vacaturesPerActiviteit[$activiteitId] = [];
                    foreach ($gewenst as $stemgroep => $aantal) {
                        if ($aantal > ($bezetteStemgroepen[$activiteitId][$stemgroep] ?? 0)) {
                            $vacaturesPerActiviteit[$activiteitId][$stemgroep] = true;
                        }
                    }
                }
                foreach ($instrumenten as $instrument) {
                    $stemgroep = bepaalStemgroep((string) $instrument, '');
                    if (isset($vacaturesPerActiviteit[$activiteitId][$stemgroep])
                        || ($stemgroep === 'viool 1' && isset($vacaturesPerActiviteit[$activiteitId]['viool 2']))) {
                        $rij['vraag_beschikbaar'] = true;
                        break;
                    }
                }
            }
        }
        unset($rij['gewenste_bezetting']);
        if (!isset($deelnemers[$id])) {
            $deelnemers[$id] = [
                'id' => $id,
                'voornaam' => $rij['voornaam'],
                'achternaam' => $rij['achternaam'],
                'email' => $rij['email'],
                'instrument' => '',
                'partij' => null,
                'plaatsingen' => [],
            ];
        }
        $deelnemers[$id]['plaatsingen'][] = $rij;
    }
    foreach ($deelnemers as &$deelnemer) {
        $deelnemer['instrument'] = implode(', ', array_unique(array_filter(
            array_column(array_filter(
                $deelnemer['plaatsingen'],
                static fn (array $plaatsing): bool => in_array($plaatsing['status'], ['ja', 'misschien'], true)
            ), 'instrument'),
            static fn ($instrument): bool => $instrument !== null && $instrument !== ''
        )));
    }
    unset($deelnemer);
    return array_values($deelnemers);
}

function plaatsingMailOverzicht(array $plaatsingen, bool $html = true): string
{
    if ($plaatsingen === []) {
        return '';
    }
    $rijen = [];
    foreach ($plaatsingen as $plaatsing) {
        $beschikbaarheid = array_key_exists('status', $plaatsing) ? $plaatsing['status'] : 'ja';
        $vraagBeschikbaar = $beschikbaarheid === 'misschien' && !empty($plaatsing['vraag_beschikbaar']);
        $geplaatst = !$vraagBeschikbaar && in_array($beschikbaarheid, ['ja', 'misschien'], true)
            && (int) $plaatsing['toegelaten'] === 1;
        [$status, $kleur] = match ($beschikbaarheid) {
            'ja', 'misschien' => $vraagBeschikbaar
                ? ['Beschikbaar?', '#d97706']
                : ($geplaatst ? ['Geplaatst', '#15803d'] : ['Niet geplaatst', '#b91c1c']),
            'nee' => ['Niet beschikbaar', '#2563eb'],
            null, '' => ['Onbekend', '#6b7280'],
            default => throw new UnexpectedValueException('Ongeldige beschikbaarheid in het plaatsingsoverzicht.'),
        };
        $partij = trim(($plaatsing['instrument'] ?? '') . ' ' . ($plaatsing['partij'] ?? ''));
        if ($geplaatst && $partij !== '') {
            $status .= ' als ' . $partij;
        }
        $waarden = [
            date('d-m-Y', strtotime($plaatsing['datum'])),
            trim(($plaatsing['omschrijving'] ?? '') . ' - ' . ($plaatsing['plaats'] ?? ''), ' -'),
            $status,
        ];
        if (!$html) {
            $rijen[] = implode(' | ', $waarden);
            continue;
        }
        $cellen = array_map(static fn (string $waarde): string => htmlspecialchars($waarde, ENT_QUOTES, 'UTF-8'), $waarden);
        $stijl = 'padding:8px 10px;border-bottom:1px solid #e5e7eb;';
        $rijen[] = '<tr><td style="' . $stijl . '">' . $cellen[0] . '</td>'
            . '<td style="' . $stijl . '">' . $cellen[1] . '</td>'
            . '<td style="' . $stijl . 'color:' . $kleur . ';font-weight:bold;">' . $cellen[2] . '</td></tr>';
    }
    if (!$html) {
        return implode("\n", $rijen);
    }
    return '<table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;">'
        . '<tr><th scope="col" style="padding:8px 10px;text-align:left;">Datum</th>'
        . '<th scope="col" style="padding:8px 10px;text-align:left;">Activiteit</th>'
        . '<th scope="col" style="padding:8px 10px;text-align:left;">Plaatsing</th></tr>'
        . implode('', $rijen) . '</table>';
}

function vulMailTemplate(string $template, array $deelnemer, array $activiteit, bool $html = true): string
{
    if ($html) {
        $template = preg_replace('/\s+data-saferedirecturl\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $template);
        if ($template === null) {
            throw new RuntimeException('Gmail-linkmetadata kon niet uit de mailinhoud worden verwijderd.');
        }
    }
    $instrument = trim((string) ($deelnemer['instrument'] ?? ''));
    $partij = trim((string) ($deelnemer['partij'] ?? ''));
    $plaats = match ($activiteit['plaats'] ?? '') {
        'Marnixzaal' => 'de Marnixzaal aan het Domplein',
        'Stadsklooster' => 'het Stadsklooster',
        default => $activiteit['plaats'] ?? '',
    };
    $waarden = [
        '{{voornaam}}' => $deelnemer['voornaam'] ?? '',
        '{{achternaam}}' => $deelnemer['achternaam'] ?? '',
        '{{instrument}}' => $instrument,
        '{{partij}}' => $partij,
        '{{instrument_partij}}' => trim($instrument . ' ' . $partij),
        '{{datum}}' => nederlandseDatumZonderJaar((string) $activiteit['datum']),
        '{{plaats}}' => $plaats,
        '{{omschrijving}}' => $activiteit['omschrijving'] ?? '',
        '{{aanmeldlink}}' => 'https://mozartopzaterdag.nl/deelnemers_aanmelden.php?email=' . rawurlencode((string) ($deelnemer['email'] ?? '')),
    ];
    $waarden = array_map(static fn ($waarde): string => htmlspecialchars((string) $waarde, ENT_QUOTES, 'UTF-8'), $waarden);
    // Alleen het zelf opgebouwde overzicht mag HTML bevatten; persoonsgegevens blijven geescapet.
    $overzicht = plaatsingMailOverzicht($deelnemer['plaatsingen'] ?? [], $html);
    $waarden['{{plaatsing}}'] = $html ? $overzicht : htmlspecialchars($overzicht, ENT_QUOTES, 'UTF-8');
    return strtr($template, $waarden);
}

function vulMailTemplateGeneriek(string $template): string
{
    return strtr($template, [
        '{{voornaam}}' => '...',
        '{{achternaam}}' => '',
        '{{instrument}}' => '',
        '{{partij}}' => '',
        '{{instrument_partij}}' => '',
        '{{datum}}' => '',
        '{{plaats}}' => '',
        '{{omschrijving}}' => '',
        '{{aanmeldlink}}' => '',
        '{{plaatsing}}' => '',
    ]);
}

function mailHtmlNaarTekst(string $html): string
{
    $html = preg_replace('/<\/(?:p|tr|table)>|<br\s*\/?>/i', "\n", $html);
    $html = preg_replace('/<\/(?:td|th)>/i', ' | ', $html);
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
}
