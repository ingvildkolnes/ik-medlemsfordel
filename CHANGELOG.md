# Changelog

## 1.2.0 - 01.12.2026
- Knappen «Bruk medlemsfordelen» (Ingvild 01.12.2026). Vises når medlemmet har fjernet medlemsfordelen i handlekurven: i meldingen «Medlemsfordelen er spart til senere.» og under teksten fra kortkoden [ik_medlemsfordel]. Knappen legger medlemsfordelen på igjen og sender medlemmet tilbake til handlekurven.

## 1.1.0 - 23.11.2026
- Oppdatering fra GitHub (modules/updater.php, samme som de andre egne pluginene). Update URI: github.com/ingvildkolnes/ik-medlemsfordel.

## 1.0.1 - 23.11.2026
- Når et medlem får ny kupong, skrives koden til det egendefinerte feltet «Medlemsfordel kode» (medlemsfordel_kode) på kontakten i FluentCRM (Ingvild 23.11.2026).

## 1.0.0 - 23.11.2026
- Første versjon. Bygget og testet på education-staging (staging-3) av Claude Code.
- Personlig WooCommerce-kupong per medlem. Saldoen er beløpet.
- Daglig kjøring: første kjøring i en ny måned fyller på for alle med taggen. Utløp ett år etter siste påfylling.
- Nye medlemmer får beløpet når taggen legges på (WP Fusion), aldri to ganger samme måned.
- Legges på automatisk i handlekurven, kan fjernes og spares. Brukt beløp trekkes fra etter kjøp, settes tilbake ved kansellering eller refusjon.
- Tekst på Min konto (LifterLMS-dashbordet og WooCommerce) og kortkoden [ik_medlemsfordel].
- Innstillingsside under WooCommerce > Medlemsfordel: beløp, tagg og oversikt.
- Funksjon for kreditt bakover (ik_mf_backfill), brukt én gang.
- Administratorer får ikke medlemsfordel.
