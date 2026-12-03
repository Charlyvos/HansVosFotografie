# Contactformulier

Het formulier staat op de contactpagina (met onderwerpkeuze) en op de homepage (naam, e-mail, bericht).
Beide sturen naar `/contact/` (of `/en/contact/`). Na een geslaagde verzending volgt een bevestiging op de contactpagina.

## Wat er gebeurt

1. De server controleert het formulier: naam, geldig e-mailadres, bericht van 10 tot 5000 tekens.
2. Beveiliging zonder externe diensten: een ondertekend formuliertoken (verloopt na 4 uur, minimaal 3 seconden oud), een verborgen veld dat alleen robots invullen, en maximaal 5 berichten per uur per IP-adres (opgeslagen als anonieme vingerafdruk in de tabel `login_attempts`).
3. Het bericht gaat per e-mail naar het adres in `mail.to`, met het adres van de bezoeker als antwoordadres (`Reply-To`).
4. Bij een fout blijft het ingevulde formulier staan, met een melding per veld.

## Lokaal testen (geen configuratie nodig)

Standaard staat `mail.transport` op `log`. Er wordt dan niets verstuurd: elk bericht komt als `.eml`-bestand in `storage/mail/`.
Dubbelklik zo'n bestand om het in Mail te openen.

## Echt versturen: wat er ingesteld moet worden

Maak `config/config.local.php` aan op de plek waar de site draait (op STRATO: een eigen bestand, niet in git) en vul in:

```php
<?php
return [
    'site_url' => 'https://www.hansvosfotografie.nl',
    'mail' => [
        'transport' => 'smtp',
        'to' => 'ADRES-DAT-DE-BERICHTEN-ONTVANGT',
        'from' => 'AFZENDERADRES-OP-HET-EIGEN-DOMEIN',
        'from_name' => 'Website Hans Vos Fotografie',
        'smtp' => [
            'host' => 'smtp.strato.de',
            'port' => 465,
            'encryption' => 'ssl',
            'username' => 'VOLLEDIG-E-MAILADRES-VAN-DE-STRATO-MAILBOX',
            'password' => 'WACHTWOORD-VAN-DIE-MAILBOX',
        ],
    ],
];
```

Wat je zelf moet regelen:

- Een bestaande mailbox bij STRATO die als afzender mag dienen (meestal moet `from` hetzelfde adres zijn als `username`).
- De SMTP-instellingen. STRATO noemt voor uitgaande mail meestal `smtp.strato.de` met poort 465 (SSL) of 587 (STARTTLS, dan `'encryption' => 'tls'`). Controleer dit in je STRATO-account, want ik heb het hier niet kunnen nagaan.
- Welk adres het primaire contactadres is. Op de huidige site staan twee verschillende adressen. Kies er een voor `mail.to` en zet het niet op de site zonder bevestiging.
- Zet het wachtwoord alleen in `config.local.php`. Dat bestand staat in `.gitignore`.

Alternatief zonder SMTP: `'transport' => 'mail'` gebruikt de `mail()`-functie van PHP. Dat werkt op veel hosting, maar komt vaker in de spam terecht.

## Testen op de echte server

1. Stuur een testbericht via het formulier.
2. Komt er niets aan: kijk in `storage/logs/php-error.log` (regel "Contactformulier: ..."), daar staat de reden (verbinding, inloggegevens, ongeldig adres).
3. Controleer ook de map met spam.

## Contactgegevens op de pagina

De contactpagina toont adres, telefoon en e-mail alleen als ze in `config/config.php` of `config.local.php` onder `contact` zijn ingevuld.
Vul ze pas in na bevestiging door Hans. Voorbeeld: `'contact' => ['email' => '...', 'phone' => '...', 'address' => 'Straat 1|1234 AB Plaats']`.
Sociale media staan onder `social` (alleen https-adressen).
Een kaart is bewust niet opgenomen: die vraagt toestemming voor cookies van een derde partij en een bevestigd adres.
