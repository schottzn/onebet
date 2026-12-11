# onebet

Komplette WordPress-Webseite für eine Fußball-Tipprunde: eigenes Theme, Tippspiel-Plugin,
Startseite, Regeln, Anmeldung/Registrierung, Impressum und Datenschutz.

## Inhalt

| Ordner | Was |
| --- | --- |
| `wordpress/onebet-theme` | Theme: Startseite, Menü, Footer, Login und Registrierung im onebet-Look |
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
