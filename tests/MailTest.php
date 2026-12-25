<?php

use PHPUnit\Framework\TestCase;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/mail.inc.php';

final class MailTest extends TestCase
{
    private string $bestand;
    private array $oudeOmgeving = [];

    protected function setUp(): void
    {
        foreach (['MOZART_GMAIL_USERNAME', 'MOZART_GMAIL_APP_PASSWORD'] as $naam) {
            $this->oudeOmgeving[$naam] = getenv($naam);
            putenv($naam);
        }
        $bestand = tempnam(sys_get_temp_dir(), 'mozart-mail-');
        self::assertNotFalse($bestand);
        $this->bestand = $bestand;
    }

    protected function tearDown(): void
    {
        foreach ($this->oudeOmgeving as $naam => $waarde) {
            putenv($waarde === false ? $naam : $naam . '=' . $waarde);
        }
        if (isset($this->bestand)) {
            unlink($this->bestand);
        }
    }

    public function testGelabeldBestandEnOngelabeldBestandBlijvenOndersteund(): void
    {
        file_put_contents($this->bestand, "# Mailaccount\ngebruikersnaam: bestand@example.org\napp_password = ab cd\n");
        self::assertSame(['bestand@example.org', 'abcd'], leesMailInstellingen($this->bestand));

        file_put_contents($this->bestand, "bestand@example.org\r\nab cd\r\n");
        self::assertSame(['bestand@example.org', 'abcd'], leesMailInstellingen($this->bestand));
    }

    public function testOmgevingswaardenOverschrijvenOnafhankelijkHunBestandswaarde(): void
    {
        file_put_contents($this->bestand, "username=bestand@example.org\npassword=bestand-wachtwoord\n");
        putenv('MOZART_GMAIL_USERNAME=omgeving@example.org');
        self::assertSame(['omgeving@example.org', 'bestand-wachtwoord'], leesMailInstellingen($this->bestand));

        putenv('MOZART_GMAIL_USERNAME');
        putenv('MOZART_GMAIL_APP_PASSWORD=om ge ving');
        self::assertSame(['bestand@example.org', 'omgeving'], leesMailInstellingen($this->bestand));

        putenv('MOZART_GMAIL_USERNAME=omgeving@example.org');
        self::assertSame(['omgeving@example.org', 'omgeving'], leesMailInstellingen($this->bestand));
    }

    public function testLegeOmgevingBehoudtBestandswaardenEnOntbrekendBestandGeeftStandaardadres(): void
    {
        putenv('MOZART_GMAIL_USERNAME=');
        putenv('MOZART_GMAIL_APP_PASSWORD=');
        file_put_contents($this->bestand, "username=bestand@example.org\npassword=bestand-wachtwoord\n");
        self::assertSame(['bestand@example.org', 'bestand-wachtwoord'], leesMailInstellingen($this->bestand));
        self::assertSame(['info@mozartopzaterdag.nl', ''], leesMailInstellingen($this->bestand . '-ontbreekt'));
    }

    public function testSmtpFoutToontHetGebruikteAccountEnDeAfzenderZonderWachtwoord(): void
    {
        $smtp = $this->createStub(SMTP::class);
        $smtp->method('getError')->willReturn([
            'smtp_code' => '550',
            'smtp_code_ex' => '5.7.0',
            'detail' => "[D1] Blocked\r\nexternal recipients",
            'error' => 'DATA END command failed',
        ]);
        $smtp->method('getLastReply')->willReturn('250 2.0.0 Ok');
        $mailer = new PHPMailer(true);
        $mailer->setSMTPInstance($smtp);
        $mailer->setFrom('afzender@example.org');
        $mailer->Username = 'account@example.org';
        $mailer->Host = 'mailout.one.com';
        $mailer->Password = 'niet-tonen-in-de-foutmelding';

        $melding = mailFoutmelding(new RuntimeException('SMTP Error: data not accepted.'), $mailer);

        self::assertStringContainsString('550 5.7.0 [D1] Blocked external recipients DATA END command failed', $melding);
        self::assertStringContainsString('Afzender: afzender@example.org', $melding);
        self::assertStringContainsString('SMTP-gebruiker: account@example.org', $melding);
        self::assertStringContainsString('SMTP-server: mailout.one.com', $melding);
        self::assertStringNotContainsString('250 2.0.0 Ok', $melding);
        self::assertStringNotContainsString($mailer->Password, $melding);
    }

    public function testBeschikbaarheidsmailStuurtCcEnGeenDubbeleKopie(): void
    {
        $bron = file_get_contents(__DIR__ . '/../onderhoud/beschikbaarheid.php');
        $begin = strpos($bron, 'if ($testModus) {', strpos($bron, '$mailer->addReplyTo'));
        $einde = strpos($bron, '$mailer->isHTML(true);', $begin);
        $ontvangersCode = substr($bron, $begin, $einde - $begin);
        $begin = strpos($bron, "if (!\$testModus && strcasecmp(\$speler['email'], 'dirkjan@pellegrina.net')");
        $einde = strpos($bron, "if (\$actie === 'vrijgekomen_plaats_bezet_met_mail'", $begin);
        $kopieCode = substr($bron, $begin, $einde - $begin);
        $mailOnderwerpGeneriek = 'Onderwerp';
        $mailTekstGeneriek = 'Beste ...';

        foreach ([
            ['speler@example.org', false, ['info@mozartopzaterdag.nl']],
            ['INFO@mozartopzaterdag.nl', false, []],
            ['speler@example.org', true, []],
        ] as [$email, $testModus, $verwachteCc]) {
            $speler = ['email' => $email, 'voornaam' => 'Speler', 'achternaam' => 'Voorbeeld'];
            $mailer = new class(true) extends PHPMailer {
                public function send(): bool
                {
                    return true;
                }
            };
            eval($ontvangersCode);
            self::assertSame($testModus ? 'dirkjan@pellegrina.net' : $email, $mailer->getToAddresses()[0][0]);
            self::assertSame($verwachteCc, array_column($mailer->getCcAddresses(), 0));

            eval($kopieCode);
            self::assertSame('dirkjan@pellegrina.net', $mailer->getToAddresses()[0][0]);
            self::assertSame([], $mailer->getCcAddresses());
            if (!$testModus) {
                self::assertSame($mailTekstGeneriek, $mailer->Body);
            }
        }
    }
}
