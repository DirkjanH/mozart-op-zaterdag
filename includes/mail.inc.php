<?php

function leesMailInstellingen(string $bestand = __DIR__ . '/_tst/MOZART_GMAIL_USERNAME.txt'): array
{
    $gebruikersnaam = 'info@mozartopzaterdag.nl';
    $wachtwoord = '';
    if (is_readable($bestand)) {
        $ongelabeldeRegels = [];
        foreach (preg_split('/\r\n|\r|\n/', trim((string) file_get_contents($bestand))) as $regel) {
            $regel = trim($regel);
            if ($regel === '' || str_starts_with($regel, '#')) {
                continue;
            }
            if (preg_match('/^([^:=]+)\s*[:=]\s*(.*)$/', $regel, $delen)) {
                $naam = strtolower(trim($delen[1]));
                $waarde = trim($delen[2]);
                if (in_array($naam, ['username', 'gebruikersnaam', 'gmail_username', 'mozart_gmail_username'], true)) {
                    $gebruikersnaam = $waarde;
                } elseif (in_array($naam, ['password', 'wachtwoord', 'app_password', 'gmail_app_password', 'mozart_gmail_app_password'], true)) {
                    $wachtwoord = preg_replace('/\s+/', '', $waarde);
                }
            } else {
                $ongelabeldeRegels[] = $regel;
            }
        }
        if ($wachtwoord === '' && isset($ongelabeldeRegels[1])) {
            $gebruikersnaam = $ongelabeldeRegels[0];
            $wachtwoord = preg_replace('/\s+/', '', $ongelabeldeRegels[1]);
        }
    }

    $gebruikersnaam = getenv('MOZART_GMAIL_USERNAME') ?: $gebruikersnaam;
    $omgevingsWachtwoord = getenv('MOZART_GMAIL_APP_PASSWORD');
    if ($omgevingsWachtwoord !== false && $omgevingsWachtwoord !== '') {
        $wachtwoord = preg_replace('/\s+/', '', $omgevingsWachtwoord);
    }

    return [$gebruikersnaam, $wachtwoord];
}

function mailFoutmelding(Throwable $fout, PHPMailer\PHPMailer\PHPMailer $mailer): string
{
    $melding = $fout->getMessage();
    if (str_contains($melding, 'SMTP Error: data not accepted.')) {
        $smtp = $mailer->getSMTPInstance();
        $smtpFout = $smtp->getError();
        $serverAntwoord = trim(implode(' ', array_filter([
            (string) ($smtpFout['smtp_code'] ?? ''),
            (string) ($smtpFout['smtp_code_ex'] ?? ''),
            (string) ($smtpFout['detail'] ?? ''),
            (string) ($smtpFout['error'] ?? ''),
        ])));
        if ($serverAntwoord === '') {
            $serverAntwoord = trim((string) $smtp->getLastReply());
        }
        $melding .= ' Serverantwoord: '
            . ($serverAntwoord !== '' ? preg_replace('/[\r\n]+/', ' ', $serverAntwoord) : 'niet beschikbaar');
    }

    return $melding . ' Afzender: ' . $mailer->From
        . '; SMTP-gebruiker: ' . $mailer->Username
        . '; SMTP-server: ' . $mailer->Host;
}
