# mozart-op-zaterdag

## Databaseschema

De PHP-pagina's gaan uit van het reeds bijgewerkte databaseschema en voeren geen
automatische `ALTER TABLE`-opdrachten uit. De losse migratiebestanden in [SQL](SQL)
blijven bewaard; voer deze niet opnieuw uit op een database waarop ze al zijn toegepast.
Voor de datum in het beschikbaarheidsoverzicht is
[de migratie beschikbaar-sinds](SQL/2026-12-25-beschikbaar-sinds.sql) nodig.
Bestaande beschikbaarheden krijgen geen geschatte datum. Vanaf de migratie wordt
het tijdstip vastgelegd zodra iemand van nee naar ja/misschien gaat of zich nieuw
als ja/misschien aanmeldt. Wisselen tussen ja en misschien behoudt het tijdstip.
Bij het bewerken van een deelnemer staat ook wanneer diens beschikbaarheid
voor het laatst is gewijzigd; oudere wijzigingen zijn onbekend.

In het aanmeldformulier wordt een niet-ingevulde beschikbaarheid als de
niet-selecteerbare optie *Onbekend* getoond: lichtoranje als deze geselecteerd
is en anders grijs. Alleen een expliciete keuze voor
**nee** wordt als nee opgeslagen; een eenmaal ingevuld antwoord kan niet via
dit formulier teruggezet worden naar onbekend. Eerder opgeslagen antwoorden
blijven ongewijzigd.

## Activiteitspagina's genereren

Bij het genereren verschijnt een afbeelding met `MOZ flyer` in de bestandsnaam
links naast de toelichting. Bij meerdere flyers wordt de eerste op bestandsnaam
gebruikt; op kleine schermen staat de flyer op volle breedte boven de tekst.
De generator toont of er een flyer is gevonden. Pas na opnieuw genereren is een
gewijzigde keuze op de activiteitspagina zichtbaar.
Als er nog geen afbeelding is, zet de browser bij het openen de eerste pagina
van een `MOZ flyer`-PDF om naar JPG en slaat deze op de website op. De PDF blijft
behouden en bestaande afbeeldingen worden niet overschreven. Hiervoor is
JavaScript nodig; de lokaal meegeleverde PDF.js-bestanden in `vendor/pdfjs` moeten
mee worden gepubliceerd. Een fout wordt op de generatorpagina getoond.

## Plaatsingen per halfjaar mailen

Op **Onderhoud > Deelnemers mailen** staan knoppen voor de eerste en tweede helft
van het huidige jaar. Vanaf 1 oktober is ook de eerste helft van het volgende
jaar beschikbaar. Het jaar wordt automatisch bepaald. Elke knop selecteert alle
deelnemers met minstens één beschikbaarheid **ja** of **misschien** in die helft,
ook wanneer zij nergens zijn geplaatst. Iedere deelnemer ontvangt één mail.

De invoegcode `{{plaatsing}}` toont een tabel met datum, activiteit, locatie en
plaatsingsbesluit voor die deelnemer. **Geplaatst** wordt groen weergegeven,
inclusief instrument en partij; **Niet geplaatst** wordt rood weergegeven.
Bij **misschien** verschijnt in plaats daarvan **Beschikbaar?** in oranje als
er een vacature voor het activiteitinstrument is. Zonder activiteitinstrument
worden alle profielinstrumenten gecontroleerd; bij viool tellen vacatures voor
beide vioolgroepen mee. De gewenste bezetting en de toegelaten deelnemers bepalen
de vacatures, zoals op de activiteitspagina. Bij `str` zijn er geen berekende
strijkersvacatures. Een beschikbaarheidsvraag wordt niet als bevestiging of
afwijzing geregistreerd.
Voor de eerste helft staan alle activiteiten in het overzicht: **Niet beschikbaar**
bij een antwoord **nee** is blauw en **Onbekend** betekent dat geen antwoord is
ingevuld. Voor de tweede helft worden deze activiteiten weggelaten. Activiteiten
buiten de gekozen helft worden altijd weggelaten. Controleer vooraf alle
toelatingsbesluiten: het systeem kent geen aparte status voor nog niet beoordeelde aanmeldingen, dus niet
toegelaten betekent hier niet geplaatst.

De standaardtekst voor een halfjaarmail bevat `{{plaatsing}}`. Handmatige
ontvangerselectie, serverconcepten, de testmail naar Dirkjan en verzending in
plukjes blijven beschikbaar. Bij het laden van een serverconcept blijven de
gekozen activiteit, doelgroep en ontvangers behouden; alleen onderwerp en
bericht worden overgenomen. De plaatsingen worden bij het starten van de
wachtrij vastgelegd. `{{datum}}`, `{{plaats}}` en `{{omschrijving}}` verwijzen bij
deze doelgroepen naar de eerste activiteit van de gekozen helft;
`{{plaatsing}}` geeft het volledige persoonlijke overzicht.

De doelgroep **Beschikbaarheid voor alle komende activiteiten onbekend** bevat
deelnemers die voor geen enkele activiteit vanaf vandaag beschikbaarheid hebben
ingevuld. Zonder komende activiteiten is deze doelgroep leeg.

## SMTP voor deelnemersmails

Deelnemersmails en de bijbehorende testmail gebruiken `mailout.one.com` op poort
465 met TLS en SMTP-authenticatie. Deze SMTP-server is uitsluitend beschikbaar
voor websites die bij One.com worden gehost. Zie de
[SMTP-instructies van One.com](https://help.one.com/hc/en-us/articles/115005594305).

Het aanmeldingsformulier en de deelnemersmailer lezen hun accountgegevens via
dezelfde functie in `includes/mail.inc.php`. Het configuratiebestand
`includes/_tst/MOZART_GMAIL_USERNAME.txt` wordt eerst gelezen; niet-lege
omgevingsvariabelen `MOZART_GMAIL_USERNAME` en `MOZART_GMAIL_APP_PASSWORD`
overschrijven daarna elk hun eigen waarde. Zonder ingesteld adres wordt
`info@mozartopzaterdag.nl` gebruikt. Deelnemersmailfouten vermelden de daadwerkelijke
afzender, SMTP-gebruikersnaam en SMTP-server, maar niet het wachtwoord.

Bij het invullen van deelnemersmails en testmails wordt het door Gmail toegevoegde
attribuut `data-saferedirecturl` verwijderd. De gewone `href`-link blijft behouden.

Mails vanuit **Beschikbaarheid** gaan in cc naar info@mozartopzaterdag.nl.
In testmodus gaat de mail alleen naar Dirkjan.

## Beheersessie

Na inloggen blijft de beheerder op dit apparaat aangemeld, ook na het sluiten en
opnieuw openen van de browser. De sessie wordt bij gebruik steeds verlengd en
verloopt na 400 dagen zonder activiteit. Gebruik **Uitloggen** op het dashboard
om de sessie direct te beëindigen.