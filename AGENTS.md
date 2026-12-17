# AGENTS.md — Dalketicker

Veranstaltungs-Aggregator für den **Kreis Gütersloh**. Sammelt Events aus vielen
fragmentierten Quellen an einem Ort. Öffentliches Projekt.

## Stack

- **Symfony 7.4 LTS** (PHP 8.4), **PostgreSQL 16**, **FrankenPHP** (App-Server),
  **Traefik** (Reverse Proxy).
- **Twig + Tailwind CSS v4** über AssetMapper + `symfonycasts/tailwind-bundle`
  (kein Node-Build). Tailwind-Theme in `assets/styles/app.css`.
- Paketmanager: **pnpm** falls JS nötig (aktuell nicht — AssetMapper).

## Lokale Entwicklung

```bash
make dc/up        # startet App+DB hinter Traefik, Setup beim 1. Lauf
make dc/shell     # Shell im App-Container
make db/fixtures  # DB neu aufsetzen + Demo-Daten
make tailwind/build
```

- App:  https://dalketicker.traefik.me
- Console-Befehle laufen **im Container**: `docker compose exec app php bin/console …`

## Deployment (Produktion)

Live unter **https://dalketicker.de** (Aliase `www.dalketicker.de` und
`dalketicker.neuhaus.nrw` → 301 auf den Apex) auf `root@neuhaus.nrw`
(`/opt/dalketicker.neuhaus.nrw/`). Geteiltes Traefik (Netz `web`, certresolver
`neuhaus`).

```bash
make deploy       # Guard (sauberer Working Tree + Rückfrage), rsync,
                  # Image-Build, Migrationen, Blue-Green-Swap, Sidecars
```

`make deploy` bricht bei unsauberem Working Tree ab (`DEPLOY_FORCE=1` zum
Erzwingen) und fragt vor dem rsync nach (`DEPLOY_YES=1` für Automatisierung).

> **WICHTIG:** Der rsync **muss `.env` ausschließen**. Die Server-`.env` enthält
> die generierten Secrets (`APP_SECRET`, `DB_PASSWORD`, mit dem das Postgres-
> Volume initialisiert wurde). Überschreibt man sie, bricht die DB-Auth.
> Das `make deploy/sync`-Target schließt `.env` bereits aus.

Prod-Image: `docker/Dockerfile.prod` (Multi-Stage, Code gebacken, Assets +
Tailwind precompiled, `APP_ENV=prod`). Fixtures gibt es in prod **nicht**
(dev-only) — Daten via `php bin/console dalketicker:seed [--demo]`.

> **Migrationen laufen, während der alte Code noch bedient** (App-Replika und
> Scheduler werden erst danach getauscht). Deshalb expand/contract: eine
> Migration muss mit dem vorherigen Release verträglich sein — Spalten erst
> hinzufügen, nie im selben Deploy umbenennen oder löschen; das Aufräumen
> kommt ein Deploy später.

Off-Host-Kopie der Backups: `make deploy/backup/pull` holt das Backup-Volume
(DB-Dumps + Freigabe-Nachweise) nach `./backups/` (git-ignoriert).

## Betrieb (Scheduler, Backup, Locks)

- **Scheduler:** Der Service `scheduler` (gleiches App-Image, `docker/cron.sh`)
  importiert alle 3 h (`dalketicker:import --all`). Quellen mit
  `minHoursBetweenRuns` in ihrer Config (gesetzt im `CatalogSeeder`, derzeit
  20 für Stadthalle GT, Gartenschaupark und Stadtbibliothek Rietberg, deren
  Programm viele Abrufe kostet) lässt ein solcher Lauf aus, bis ihr letzter
  erfolgreicher Lauf so alt ist; mit Key aufgerufen laufen sie immer. Nachts
  fährt der Scheduler die AI-Pflege: 03:15 `dedup-ai`, 03:45 `categorize-ai --apply`, 04:15
  `summarize-ai --apply`, 04:45 `rededup`; sonntags 05:15
  `prune-unseen --apply`; montags 05:30 `sport:check --all` (siehe Sport-Rubrik). Logs: `docker compose -f docker-compose.prod.yml logs scheduler`.
- **KI:** Dedup, Kategorien, Kurzvorschau und der Spam-Filter des
  Kontaktformulars laufen über die Claude API (offizielles SDK
  `anthropic-ai/sdk`), gebündelt in `App\Ai\ClaudeClient`. Konfiguration in der
  Server-`.env`: `ANTHROPIC_API_KEY` und optional `ANTHROPIC_MODEL` (Standard
  `claude-sonnet-5-5`). Ohne Key überspringen die Pässe sich selbst, das
  Kontaktformular lässt dann alles durch. Tests laufen über
  `tests/Ai/FakeClaude.php` ohne Netz.
- **Quellen-Check:** Täglich 07:30 prüft `dalketicker:health --notify`, ob eine
  aktive Quelle fehlschlägt, nicht mehr läuft oder seit drei Tagen nichts
  liefert, obwohl noch Termine von ihr anstehen (`App\Service\SourceHealth`).
  Mit `ALERT_WEBHOOK_URL` in der Server-`.env` geht die Liste als Text an diese
  Adresse, aber nur wenn sie sich geändert hat. Ohne die Variable steht das
  Ergebnis nur im Scheduler-Log.
- **DB-Backup:** Sidecar `db-backup` (`docker/backup.sh`) zieht täglich gegen
  03:00 einen `pg_dump -Fc` ins Volume `dalketicker-db-backups`, Aufbewahrung
  14 Tage. Manuell: `make deploy/backup`. Restore via `pg_restore`.
- **Locks:** Die Console-Commands sichern sich selbst per flock — Überlappung
  von Scheduler- und Hand-Läufen ist unkritisch.
- **Bildcache:** Der Bildproxy legt proxied Bilder unter
  `var/uploads/dalketicker_images` ab (Volume `dalketicker-uploads`). Aufgeräumt
  wird im Request selbst: jeder Treffer hält seinen Eintrag frisch, und grob
  jeder 100. Fehltreffer wirft Einträge raus, die 60 Tage niemand abgerufen hat
  (`ImageProxyController::sweepCache`). Kein Cron — der `scheduler`-Container
  mountet das uploads-Volume nicht und käme an die Dateien gar nicht heran.

## Konventionen

- **Keine Emojis** — weder im UI/Design noch in Templates oder Commit-Messages.
  Icons als Inline-SVG (siehe `_logo.html.twig`, `event/show.html.twig`).
  Einzige Ausnahme, von Marc am 16.12.2026 so gewählt: die Sport-Icons der
  Sport-Rubrik (Fluent Emoji als SVG-Dateien, entsättigt, siehe dort).
- UI-Sprache ist **Deutsch**. Datumsformatierung über die `de_*`-Twig-Filter
  (`App\Twig\GermanDateExtension`), nicht über `intl` zur Laufzeit.
- PHP: `declare(strict_types=1)`, typed properties, Konstruktor-Injection.
- Kleine, gut benannte Methoden; dem umgebenden Stil folgen.
- Keine Co-Authored-By-Signaturen in Commits.

## Architektur

- **Entities:** `Event`, `Venue`, `Source`, `Category` (+ Enums `SourceType`,
  `EventStatus`); für die Sport-Rubrik `SportProvider`, `SportPage`,
  `SportOffer`.
- **Dedup, zweistufig:** innerhalb einer Quelle über `(source, externalId)`
  (Upsert); quellenübergreifend über `dedupKey` (= normalisierter Titel + Tag +
  Ort) → spätere Treffer werden `EventStatus::Duplicate` und via `duplicateOf`
  verlinkt, damit sie nicht doppelt erscheinen.
- **Listing/Filter:** `EventRepository` + `App\Search\EventFilter`
  (Mehrfach-Kategorie über `kategorie[]`, Suche, Ort, Zeitraum). Sidebar-Filter
  in `templates/event/_sidebar.html.twig` (Checkboxen, Auto-Submit).

- **Öffentliche JSON-API:** `ApiController` unter `/api/v1` (`events`,
  `events/{id}`, `categories`, `cities`), Doku für Menschen unter `/api`
  (`templates/page/api.html.twig`). Ohne Schlüssel, CORS offen, 5 Minuten
  cachebar, pro IP gebremst (`framework.rate_limiter.api`). Filter sind die des
  Listings (`EventFilter`), Terminserien werden hier aber nicht zusammengefasst.
  Die Ausgabe läuft ausschließlich über die Feld-Whitelist in
  `App\Api\EventNormalizer` — dort gelten dieselben Schranken wie auf der Seite
  (facts-only: kein Text, kein Bild; Bild nur mit Freigabe). Neue Felder dort
  ergänzen und in der Doku-Seite nachziehen; `/api/v1` bleibt abwärtskompatibel.

### Sport-Rubrik (`/sport`)

Wochenangebote der Vereine ("Tischtennis Erwachsene, mittwochs 19:30, Turnhalle
Marienschule"). Sie haben kein Datum und sind deshalb keine `Event`s, sondern ein
eigener Typ. Kurse mit Startdatum und datierte Sporttermine bleiben Events und
stehen auf der Sportseite daneben.

- **Daten:** `SportProvider` (Verein, Kommune …) → `SportPage` (Adresse der
  Seite mit den Zeiten, optional eine Link-Regel für PDF-Pläne mit wechselndem
  Dateinamen oder Listen über mehrere Seiten) → `SportOffer` (eine Gruppe an
  einem Wochentag zu einer Uhrzeit). Sportarten und ihre 13 Gruppen stehen im
  Code (`App\Sport\SportCatalog`), dort auch je Gruppe und je Sportart ein
  Icon.
- **Icons:** flache Fluent Emoji (Microsoft, MIT, Lizenztext liegt bei) als
  SVG-Dateien in `assets/sport-icons/`, eingebunden über
  `templates/sport/_icon.html.twig`. Die Farben sind auf 65 % Sättigung
  gedämpft: ein Wert in `assets/styles/app.css` (`.sport-icon`). Neue Sportart:
  Datei aus dem Paket `@iconify-json/fluent-emoji-flat` ergänzen und in
  `SportCatalog::ICONS` eintragen; ein Test prüft, dass jede Zuordnung eine
  Datei hat und keine Datei unbenutzt herumliegt.
- **Abgleich** (`dalketicker:sport:check`, `App\Sport\SportChecker`):
  `SportPageFetcher` holt die Seiten (HTML oder PDF über `pdftotext`) und bildet
  eine Prüfsumme. Unverändert → nur "Stand" fortschreiben, kein KI-Aufruf.
  Geändert → `SportExtractor` lässt die KI alle Wochenzeiten melden (ein
  Sammelaufruf je Seite), prüft jede Meldung (bekannte Sportart, Zeit steht
  wörtlich im Seitentext, keine Kontaktdaten) und `SportSync` vergleicht in
  Code mit dem Bestand: neu, geändert, bestätigt, fehlt. Findet eine Lesung
  weniger als halb so viele Zeiten, wie die Seiten Zeitspannen tragen, steht das
  als Hinweis beim Anbieter in `/admin/sport`. Die KI bekommt die Adresse der
  Seite mit, weil Abteilungsseiten ihre Sportart oft nur dort nennen
  (`fechten.verein.example/trainingszeiten`).
- **Freigabe:** Nichts davon ist sofort sichtbar. Neues, Änderungen und
  Wegfall warten unter `/admin/sport` auf ein Ja oder Nein. Ausnahme: Fehlt ein
  gezeigtes Angebot in zwei Läufen in Folge, wird es abgeschaltet (der zweite
  Lauf liest dafür auch eine unveränderte Seite neu).
- **Aktualität:** Jedes Angebot zeigt "Stand" (zuletzt so auf der Seite
  gesehen). Was 60 Tage nicht bestätigt wurde, fällt aus der Liste
  (`SportOfferRepository::STALE_AFTER_DAYS`). Fehlgeschlagene oder ausgefallene
  Prüfungen meldet der Quellen-Check.
- **Personendaten:** Die Seiten nennen Übungsleiter mit privaten Nummern.
  Telefonnummern und Mailadressen werden vor dem KI-Aufruf geschwärzt, das
  Meldeschema hat kein Feld für Namen, und der Seitentext wird nie gespeichert
  oder geloggt, nur seine Prüfsumme. Bei neuen Feldern so lassen.
- **Neuen Anbieter anbinden:** erst `dalketicker:sport:probe <url>
  [--follow=<regex> --follow-mode=first|all]` (liest probeweise, schreibt
  nichts), dann den Anbieter in `CatalogSeeder::sportProviderDefs()` eintragen,
  `dalketicker:seed`, `dalketicker:sport:check <kürzel>` und unter
  `/admin/sport` übernehmen. Sperren (403, Login, Bot-Schutz) nicht umgehen.
  Stehen die Zeiten eines Vereins je Abteilung auf einer eigenen Seite, bekommt
  jede Seite einen eigenen Eintrag (so verlinkt jedes Angebot auf seine Seite);
  eine Link-Regel nur, wo die Adressen wechseln. Erst mit `--no-ai` zählen, ob
  die Seite überhaupt Uhrzeiten trägt. Rasterpläne (eine Tabelle mit einer
  Spalte je Halle oder Platz, Mannschaften als Kürzel) liest die Auslese nur
  lückenhaft und von Lauf zu Lauf verschieden: nicht anbinden, solange es
  dafür keinen eigenen Leser gibt (für PDF-Hallenpläne gibt es zwei, siehe
  unten). Seiten, deren Titel eine Person nennt,
  bleiben draußen, ebenso Seiten, die erkennbar einen alten Stand zeigen
  (Kursdaten oder "gültig bis" aus dem Vorjahr), und Sammellisten, die nur
  wiederholen, was beim Verein selbst steht. Welche der recherchierten Quellen
  angebunden sind und warum die übrigen nicht, steht nicht im Repo, sondern in
  zwei Bestandslisten neben der Recherche (Spalten `stand_anbindung`, `grund`).
- **Seite:** drei Ansichten derselben Auswahl: Wochenplan (ein Wochentag, bei
  wenigen Treffern die ganze Woche), Übersicht (`?ansicht=uebersicht`: wer
  bietet welche Sportart) und Karte (`?ansicht=karte`: die Orte des Kreises mit
  der Zahl ihrer Wochenzeiten). Alle Filter sind Links (`App\Sport\SportFilter`).
- **Karte:** eine eigene, eingecheckte Ortskarte je Ticker
  (`config/sport_maps/<region>.json`, bisher nur `guetersloh`; ohne Datei gibt
  es die Ansicht nicht). Sie wird einmalig mit `dalketicker:sport:map <region>`
  aus den amtlichen Gemeindegrenzen gebaut (Geobasis NRW, DVG2, Datenlizenz
  Deutschland Zero 2.0). Zur Laufzeit wird nichts von fremden Servern geladen;
  das soll auch so bleiben, wenn später Hallen als Punkte dazukommen (echte
  Kartenkacheln nur nach einem Klick des Besuchers).
- **Hallenpläne der Städte (PDF):** Als Text sind sie nicht lesbar, deshalb
  bekommt jede PDF-Seite mit Wochentagen zwei Versuche, bevor sie als
  Fließtext gilt (`SportPageFetcher::hallPlan`): `App\Sport\RuledTable` für
  Pläne, die als Raster gezeichnet sind (Wochentage oben, Uhrzeiten links,
  eine Belegung ist ein Feld von ihrer Anfangs- bis zu ihrer Endlinie; bisher
  Rietberg), und `App\Sport\SlotList` für Listen mit einer Zeile je Zeitfenster
  (Schloß Holte-Stukenbrock). Beide bauen die Tabelle aus den gezeichneten
  Linien nach (`pdftocairo -svg`, `pdftotext -bbox`) und geben je Belegung eine
  Zeile aus, die dann wie jede Seite gelesen wird. Schulzeiten und Zellen mit
  Kontaktdaten bleiben draußen, der Fußbereich mit dem Hallenwart gehört nicht
  zur Tabelle. Bei solchen Plänen ist der Anbieter die Stadt; der Verein steht
  im Titel ("Tennis (RW Mastholte)"). Borgholzhausens Plan (mehrere Hallen
  nebeneinander, Zeiten im Zellentext) liest noch keiner der beiden.
- **Arten von Anbietern:** Verein, Kommune, Bildungsträger, Studio (gewerblich:
  Fitness- und Kampfsportstudios, Tanzschulen, Praxen; auf der Seite so
  gekennzeichnet) und sonstige.
- **Sportarten ohne Zeiten:** Vereine und Studios, die ihre Sportarten nennen,
  aber keine lesbaren Zeiten veröffentlichen, stehen in
  `App\Sport\ListedProviders` (aus den Vereinsregistern der Städte und den
  Seiten der Anbieter). Sie haben keine Seite und werden nie geprüft. In der
  Übersicht erscheinen sie je Sportart als "Zeiten auf Anfrage", aber erst,
  wenn ein Admin sie unter `/admin/sport` einblendet
  (`listed_sports_shown`); der Seed fasst diese Entscheidung nicht an.
- **Kurse mit Startdatum** sind Termine im Ticker, keine Wochenangebote: Die
  Sportkurse des SportBildungswerks liest der Importer `sbw_nrw`
  (Quelle `sbw_guetersloh`), VHS-Kurse kommen über `vhs_gt` und `vhs_re`. Ein
  Wochenangebot, dessen Hinweis sagt, dass der Kurs vorbei ist ("08.09. bis
  08.12.", "ab 10.09., 8 Termine"), fällt beim Abgleich weg
  (`OfferDraft::remarkSaysEnded`).
- **Doppelungen:** Hallenpläne und Sammellisten nennen, was auch beim Verein
  steht. Die Freigabeliste markiert solche Zeilen mit "evtl. doppelt" (gleicher
  Wochentag, gleiche Anfangszeit, gleicher Ort, gleiche Sportart bei einem
  anderen Anbieter); entscheiden muss ein Mensch.
- **Wofür:** Neben Sportart, Ort und Tag lässt sich nach dem Zweck filtern
  (`?ziel=abnehmen`, Rücken, Ausdauer, Entspannung, Reha, Fit im Alter …). Ein
  Ziel ist eine Lesart des Tickers und wird nie gespeichert:
  `App\Sport\SportGoals` leitet es bei jedem Aufruf aus Sportart, Gruppenname
  und Hinweis ab. Die Listen dort zu ändern wirkt sofort, ohne Migration und
  ohne neue Auslese. Die Seite sagt dazu, dass das keine Angabe des Vereins
  ist. Mit gewähltem Ziel zeigt die Randspalte passende Kurse und Vorträge aus
  dem Ticker (Wörter im Titel, jede Kategorie).
- **Sichtbarkeit:** Der Menüpunkt "Sport" erscheint je Ticker mit dem ersten
  veröffentlichten Angebot (`sport_available()`). Admins sehen mit
  `/sport?vorschau=1` auch, was noch auf Freigabe wartet.

### Neue Quelle anbinden

1. `SourceImporter` implementieren (Tag `app.source_importer`, eindeutiger
   `getKey()`), gibt `ImportedEvent`-DTOs zurück. Vorlage: `IcsImporter`.
2. `Source`-Datensatz in `CatalogSeeder` ergänzen (`importer` = der Key) und
   `enabled` setzen.
3. Import: `php bin/console dalketicker:import <key>` bzw. `--all`
   (`--dry-run` zum Testen). `EventImporter` übernimmt Upsert + Dedup + Slug.

Quellen-Recherche-Hinweis: Mehrere lokale Seiten hängen am selben Backend
("auf Schlühr"). Wenn das eine ICS/JSON-Schnittstelle hat, deckt ein Importer
mehrere Quellen ab — vor dem HTML-Scraping prüfen.
