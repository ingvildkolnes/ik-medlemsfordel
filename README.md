# IK Medlemsfordel

Sist oppdatert: 01.12.2026

> Kilde: utkast skrevet av Claude Code 23.11.2026, etter planen i `prosjekter/nettbutikk/Medlemskreditt | Plan for plugin.md`.

Gir medlemmer med taggen «ACCESS: medlemskap» (WP Fusion) 20 kr til gode i nettbutikken hver måned. Ordet «kreditt» brukes ikke i noe kunden ser. Kunden ser «Medlemsfordel».

## Slik virker den
- Hvert medlem har én kupong (Markedsføring > Kuponger, kode `medlemsfordel-...`), låst til medlemmets e-post. Beløpet på kupongen er saldoen og kan rettes der
- Daglig kjøring (`ik_mf_daily`). Første kjøring i en ny måned gir 20 kr og setter utløp ett år frem
- Nytt medlem: får 20 kr når taggen legges på
- Knappen «Bruk medlemsfordelen» legger fordelen på igjen hvis medlemmet har fjernet den i handlekurven (1.2.0)
- Saldo, dato og kode skrives til FluentCRM-feltene medlemsfordel_saldo, medlemsfordel_gjelder_til og medlemsfordel_kode hver gang kupongen lagres (1.3.0)
- Kupongen legges på automatisk i handlekurven. Fjerner medlemmet den, huskes det til neste kjøp
- Etter kjøp (behandles, fullført, venter) trekkes brukt beløp fra. Kansellert eller refundert: beløpet settes tilbake
- FluentCRM: koden skrives til feltet «Medlemsfordel kode» på kontakten når kupongen lages (fra 1.0.1)
- Min konto: «Medlemsfordel: Du har X kr til gode i butikken, som takk for at du er med. Gjelder til [dato].»

## Krav
WooCommerce og WP Fusion. Sidens cron må kjøre: education har `DISABLE_WP_CRON`, så serveren må kjøre wp-cron.

## Oppdatering
Fra 1.1.0 sjekker pluginen siste release på github.com/ingvildkolnes/ik-medlemsfordel (tag vX.Y.Z med zip som vedlegg), som de andre egne pluginene.

## Filer
- `ik-medlemsfordel.php` - hele pluginen
- `README.md` - denne fila
- `CHANGELOG.md` - versjonslogg
- `modules/updater.php` - oppdatering fra GitHub-release

## Endringslogg
- 23.11.2026 - versjon 1.1.0: oppdatering fra GitHub
- 23.11.2026 - versjon 1.0.1: kode til FluentCRM
- 23.11.2026 - versjon 1.0.0 laget
- 01.12.2026 - versjon 1.2.0: knappen «Bruk medlemsfordelen»
- 01.12.2026 - versjon 1.3.0: saldo, dato og kode til FluentCRM
