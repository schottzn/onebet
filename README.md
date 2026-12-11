# onebet

Komplette WordPress-Webseite für eine Fußball-Tipprunde: eigenes Theme, Tippspiel-Plugin,
Startseite, Regeln, Anmeldung/Registrierung, Impressum und Datenschutz.

## Inhalt

| Ordner | Was |
| --- | --- |
| `wordpress/onebet-theme` | Theme: Startseite, Menü, Footer, Login und Registrierung im onebet-Look |
| `wordpress/onebet-import` | Plugin „onebet Liga-Import“: ganze Ligen samt Spielplan importieren, Live-Stände, Ergebnisse und Quoten automatisch nachtragen |
| `wordpress/onebet` | Plugin: Tippspiel-Seite, Datenbank-Tabelle, REST-API mit Rechteprüfung, legt beim Aktivieren alle Seiten und Menüs an |
| `index.html` | Die Tippspiel-App selbst (läuft auch allein auf claude.ai) |
| `dist/` | Fertige ZIPs zum Hochladen |
| `docker-compose.yml` | Lokale Testinstallation |

Nach jeder Änderung an `index.html`: `./build.sh` ausführen, das kopiert die App ins Plugin und baut die ZIPs neu.

## Installation auf einer IONOS-Subdomain

1. **Subdomain anlegen**: IONOS → Domains & SSL → deine Domain → Subdomain hinzufügen (z. B. `tipp.deine-domain.de`).
2. **WordPress installieren**: IONOS → WordPress (Managed WordPress) → neue Installation auf der Subdomain. Sprache Deutsch wählen.
3. **SSL aktivieren**: für die Subdomain ein SSL-Zertifikat zuweisen, damit sie mit `https://` läuft.
4. **Theme hochladen**: im WordPress-Admin Design → Themes → Hinzufügen → Theme hochladen → `dist/onebet-theme.zip` → Aktivieren.
5. **Plugin hochladen**: Plugins → Installieren → Plugin hochladen → `dist/onebet-plugin.zip` → Aktivieren.
   Das Plugin legt dabei automatisch an: Startseite, Tippspiel, Regeln, Impressum, Datenschutz, Haupt- und Footer-Menü,
   schaltet die Registrierung frei (neue Konten sind „Abonnent“) und setzt die Startseite.
6. **Impressum und Datenschutz ausfüllen**: Seiten → Impressum / Datenschutz, die gepunkteten Platzhalter ersetzen.
7. **Erste Tipprunde anlegen**: auf der Seite „Tippspiel“ als Admin eine Runde anlegen, Spielplan einfügen, fertig.

## Liga-Import, Live-Ergebnisse und Quoten

Das Plugin `dist/onebet-import.zip` (braucht „onebet Tipprunde“) holt Wettbewerbe direkt aus offenen Fußball-APIs:

| Quelle | Wofür | Schlüssel |
| --- | --- | --- |
| [OpenLigaDB](https://www.openligadb.de) | 1./2./3. Liga, DFB-Pokal, WM/EM u. a., inkl. Live-Toren | keiner |
| [football-data.org](https://www.football-data.org) | Premier League, La Liga, Serie A, Ligue 1, Champions League, WM/EM … | kostenlos nach Registrierung |
| [The Odds API](https://the-odds-api.com) | Quoten (Durchschnitt mehrerer Buchmacher, 1 · X · 2) | kostenlos, 500 Abfragen/Monat |

Im Admin unter **Liga-Import**: Wettbewerb und Saison wählen, neue oder vorhandene Tipprunde, „Automatisch aktualisieren“ anhaken, importieren.

- **Spielplan**: alle Spiele mit Spieltag und Anstoß. Zweimal am Tag abgeglichen, damit Verlegungen und neu feststehende Pokal-Paarungen ankommen.
- **Live**: Solange ein Spiel läuft (bis 150 Minuten nach Anpfiff), wird jede Minute der Zwischenstand geholt. Die App zeigt ihn rot mit „Live“ und den Punkten, die der Tipp gerade bringen würde. Gewertet wird erst das Endergebnis.
- **Ergebnisse**: Endergebnis nach 90 Minuten (bei football-data.org `regularTime`, wenn es Verlängerung gab). Von Hand eingetragene Ergebnisse bleiben, bis die Quelle eins liefert.
- **Quoten**: alle 6 Stunden für kommende Spiele, Zuordnung über Anstoßzeit und Mannschaftsnamen. Werden in der Tippabgabe angezeigt.

Spiele bekommen feste IDs (`ol-<id>` bzw. `fd-<id>`), ein erneuter Import legt also nichts doppelt an.

### WP-CLI

```sh
wp onebet-import leagues --season=2026          # Wettbewerbe bei OpenLigaDB
wp onebet-import import bl1 --season=2026       # neue Tipprunde mit der Bundesliga 2026/27
wp onebet-import import PL --source=footballdata --round=<runden-id>
wp onebet-import status
wp onebet-import sync                           # alles sofort abgleichen
```

### Zuverlässige Live-Updates

Empfohlen bei IONOS: WP-Cron abschalten und per Server-Cron laufen lassen. Sonst startet WordPress jede Minute bei einem Besucheraufruf einen zusätzlichen PHP-Prozess. In `wp-config.php` vor „That's all“ eintragen:

```php
define('DISABLE_WP_CRON', true);
```

und den Cronjob unten einrichten. Der Abgleich ist gegen parallele Läufe gesperrt, bricht nach 20 Sekunden ab und holt Live-Stände je Spieltag mit einer Abfrage (Timeout 6 Sekunden).

WP-Cron läuft nur, wenn jemand die Seite aufruft. Die offene Tippspiel-Seite fragt alle 20 Sekunden nach und stößt damit die Updates an. Damit es auch ohne Besucher läuft, einen Cronjob auf dem Server einrichten, z. B. bei IONOS:

```sh
* * * * * cd ~/clickandbuilds/Onebetch && php wp-cli.phar cron event run --due-now >/dev/null 2>&1
```

## Datenbank (ab onebet 2.0)

Alle Daten liegen in eigenen Tabellen der WordPress-Datenbank (bei IONOS: MariaDB), Präfix wie WordPress (meist `wp_`):

| Tabelle | Inhalt | Schlüssel |
| --- | --- | --- |
| `onebet_rounds` | Tipprunden mit Liga und Punkteregeln (exakt, Tordifferenz, Tendenz) | `id` |
| `onebet_matches` | Spiele: Liga, Spieltag, Anstoß (UTC), Teams, Ergebnis, Live-Stand, Quoten | `round_id, id` |
| `onebet_members` | Wer in welcher Runde mitspielt | `round_id, user_id` |
| `onebet_tips` | Ein Tipp pro Spieler und Spiel | `round_id, match_id, user_id` |
| `onebet_bonus` | Bonusfragen mit Frist, Punkten und Lösung | `id` |
| `onebet_bonus_answers` | Antworten der Spieler | `bonus_id, user_id` |

Beim Update von 1.x legt das Plugin die Tabellen an und übernimmt einmalig alle Daten aus `onebet_docs`.
Die alte Tabelle bleibt als Sicherung stehen und kann später gelöscht werden.

Der Server gibt fremde Tipps erst ab Anpfiff heraus und fremde Bonus-Antworten erst nach Ablauf der Frist.
Tipps nach Anpfiff lehnt er ab.

Schnittstelle: `wp-json/onebet/v2/` (`state`, `rounds`, `rounds/<id>/matches`, `rounds/<id>/tips/<spiel>`, `bonus/<id>` …), nur für angemeldete Benutzer.
Für andere Plugins (z. B. den Liga-Import) gibt es `onebet_doc_get()`, `onebet_doc_children()` und `onebet_doc_put()`.

### Update per WP-CLI

```sh
wp plugin install https://github.com/schottzn/onebet/raw/sql-datenbank/dist/onebet-plugin.zip --force
wp plugin install https://github.com/schottzn/onebet/raw/sql-datenbank/dist/onebet-import.zip --force   # falls der Liga-Import genutzt wird
wp option get onebet_migrated_v1   # zeigt, wie viele Runden, Spiele und Tipps übernommen wurden
```

## Rechte

- Tippen dürfen alle angemeldeten Benutzer, jeder nur seine eigenen Tipps.
- Tipprunden anlegen dürfen Autoren, Redakteure und Admins (Filter `onebet_can_create_round`).
- Spiele und Ergebnisse ändert nur, wer die Runde angelegt hat, oder ein Admin.
- Tipps anderer werden in der App erst ab Anpfiff angezeigt.

## Lokal testen

```sh
cp .env.example .env   # Passwörter setzen
docker compose up -d
# dann http://localhost öffnen
```
