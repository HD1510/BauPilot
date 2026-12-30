# Betrieb und Deployment

Vorlagen für den Serverbetrieb laut Architekturblatt Abschnitt 10
(eine Hetzner-Instanz, Nginx + PHP-FPM + PostgreSQL, Deploy über
Laravel Forge oder Ploi). Alles hier sind **Vorlagen** — Pfade,
Benutzer und Domain beim Einrichten anpassen.

## Dateien

| Datei | Zweck |
| --- | --- |
| `deploy.sh` | Deploy-Ablauf (Composer, npm build, Migrationen, Caches, Worker-Neustart) — als Forge-/Ploi-Deploy-Skript oder von Hand |
| `baupilot-worker.service` | systemd-Vorlage für den Queue-Worker (Datenbank-Treiber, automatischer Neustart) |

## Scheduler (Cron)

Der Laravel-Scheduler läuft als minütlicher Cron-Eintrag des
Web-Benutzers (Forge/Ploi richten das über ihre Scheduler-Funktion ein):

```cron
* * * * * cd /var/www/baupilot && php artisan schedule:run >> /dev/null 2>&1
```

Er ruft um 05:30 die verbundenen Firmenpostfächer ab (Startseite),
verschickt den täglichen Digest (06:00 Europe/Vienna) und schreibt
minütlich den Heartbeat für die Betriebsüberwachung.

## Betriebsüberwachung

Zwei Endpunkte für den externen Uptime-Check:

- `GET /up` — einfacher Ping (Framework-Standard, immer 200 solange die App läuft).
- `GET /up/details?token=…` — meldet Plattenfüllstand, Queue-Rückstau
  (Alter des ältesten wartenden Jobs) und den Zeitstempel des letzten
  Scheduler-Laufs. Bei Überschreiten der Schwellwerte antwortet er mit
  **503**, der Uptime-Check schlägt also ohne JSON-Parsen Alarm.

Konfiguration in `config/monitoring.php` bzw. `.env`:
`HEALTH_CHECK_TOKEN` (Zugriffsschutz, in Produktion setzen),
`HEALTH_DISK_WARN_PERCENT` (Standard 90), `HEALTH_QUEUE_MAX_AGE_MINUTES`
(15), `HEALTH_SCHEDULER_MAX_AGE_MINUTES` (10).

Den Uptime-Check auf `/up/details` zeigen lassen — dann ist ein
hängender Worker oder ausgefallener Cron sofort sichtbar, nicht erst
beim ausbleibenden Digest.

## BauPilot als Programm am Arbeitsplatz (PWA)

BauPilot ist als PWA installierbar — Voraussetzung ist nur HTTPS
(lokal genügt `localhost`). Auf Windows-Rechnern: Seite in **Edge oder
Chrome** öffnen, dann Menü → **„BauPilot installieren“** (Edge:
„Apps → Diese Website als App installieren“). Danach läuft BauPilot
im eigenen Fenster mit Icon in Startmenü/Taskleiste; Updates kommen
automatisch mit jedem Deploy, es ist nichts zu verteilen. Am Handy
analog über „Zum Startbildschirm hinzufügen“ — darüber kommt später
auch Web-Push (M6).

## Backup

`deploy/backup.sh` sichert jede Nacht die Datenbank und die
Dokumentenablage (`storage/app/documents`). Beides wird mit **age**
asymmetrisch verschlüsselt: Am Server liegt nur der öffentliche
Schlüssel — zurücklesen kann nur, wer den privaten Schlüssel hat. Ein
Angreifer am Server kommt damit nicht an alte Sicherungen.

### Einmalig einrichten

1. Am **eigenen Rechner** (nicht am Server) ein Schlüsselpaar erzeugen
   und die Datei sicher verwahren (Passwortmanager, zusätzlich Ausdruck):

   ```sh
   age-keygen -o baupilot-backup-key.txt
   ```

   Die Ausgabe zeigt den öffentlichen Schlüssel (`age1…`).

2. Am Server `age` installieren (`apt install age`) und die Datei
   `~/.baupilot-backup.env` anlegen (Rechte `600`, nicht ins Repository):

   ```sh
   BACKUP_AGE_RECIPIENT=age1…          # öffentlicher Schlüssel aus Schritt 1
   BACKUP_RCLONE_REMOTE=               # optional, z. B. hetzner:baupilot-backup
   BACKUP_HEALTHCHECK_URL=             # optional, z. B. https://hc-ping.com/…
   ```

3. In Forge unter **Scheduler** einen täglichen Job anlegen:

   ```sh
   bash /home/forge/baupilot.hd5.at/deploy/backup.sh
   ```

Die Sicherungen liegen in `~/backups/baupilot` und werden nach 30 Tagen
gelöscht (`BACKUP_KEEP_DAYS`).

**Auslagern:** Eine Sicherung, die nur am selben Server liegt, hilft
nicht, wenn der Server weg ist. Mit `BACKUP_RCLONE_REMOTE` kopiert das
Skript jede Sicherung zusätzlich in einen Bucket (rclone einmalig mit
`rclone config` einrichten, am besten mit einem Schlüssel, der nur
schreiben darf).

**Überwachen:** Mit `BACKUP_HEALTHCHECK_URL` meldet sich das Skript nach
jedem Erfolg bei einem Dienst wie healthchecks.io. Bleibt die Meldung
aus, kommt ein Alarm — ein still ausgefallenes Backup fällt sonst erst
auf, wenn man es braucht.

### Zurückspielen

Am Rechner mit dem privaten Schlüssel:

```sh
# Datenbank
age --decrypt -i baupilot-backup-key.txt db-2026-11-19_0300.sql.gz.age \
    | gunzip | psql --host=… --username=… baupilot

# Dokumente
age --decrypt -i baupilot-backup-key.txt dokumente-2026-11-19_0300.tar.gz.age \
    | tar --extract --gzip --directory storage/app/documents
```

Einmal im Monat testweise zurückspielen — ein Backup, das nie
zurückgelesen wurde, ist nur eine Hoffnung.

## Firmenpostfach (Microsoft 365) für die Startseite

Die Startseite zeigt jeden Morgen die neuen E-Mails des Firmenpostfachs,
sortiert und zusammengefasst. Dafür muss BauPilot **einmalig** bei
Microsoft als App eingetragen werden. Das macht ein Administrator des
Microsoft-365-Kontos; es kostet nichts.

### 1. App bei Microsoft eintragen

1. <https://entra.microsoft.com> öffnen und mit dem Administrator-Konto
   anmelden → **Identität → Anwendungen → App-Registrierungen → Neue
   Registrierung**.
2. Name: `BauPilot`. Unterstützte Kontotypen: **Nur Konten in diesem
   Organisationsverzeichnis**.
3. Umleitungs-URI: Plattform **Web**, Adresse
   `https://<ihre-domain>/mailbox/callback` (die genaue Adresse zeigt
   BauPilot unter Startseite → Zahnrad „Postfach verwalten" an).
   → **Registrieren**.
4. Auf der Übersichtsseite zwei Werte notieren: **Anwendungs-ID
   (Client)** und **Verzeichnis-ID (Mandant)**.
5. **Zertifikate & Geheimnisse → Neuer geheimer Clientschlüssel** →
   Gültigkeit 24 Monate → den angezeigten **Wert** sofort kopieren (er
   wird nur einmal angezeigt). Ablaufdatum im Kalender vormerken.
6. **API-Berechtigungen → Berechtigung hinzufügen → Microsoft Graph →
   Delegierte Berechtigungen**: `Mail.Read`, `offline_access`,
   `User.Read` (und `Mail.Read.Shared`, falls die Firmenadresse ein
   geteiltes Postfach ist). BauPilot liest nur – Senden, Verschieben und
   Löschen sind nicht freigegeben. Zeigt die Seite den Knopf
   **„Administratorzustimmung für … erteilen"**, diesen anklicken – sonst
   scheitert die Anmeldung später mit „Genehmigung erforderlich".

### 2. Werte am Server hinterlegen

In der `.env` (Forge: Site → Environment), danach neu deployen bzw.
`php artisan config:cache`:

```dotenv
MICROSOFT_CLIENT_ID=<Anwendungs-ID (Client)>
MICROSOFT_CLIENT_SECRET=<Wert des geheimen Clientschlüssels>
MICROSOFT_TENANT=<Verzeichnis-ID (Mandant)>
```

### 3. Postfach verbinden

In BauPilot als Administrator: **Startseite → „Postfach verbinden"** →
bei Microsoft mit dem Firmenkonto anmelden und zustimmen. Der erste
Abruf läuft sofort; danach jeden Morgen um 05:30 (Scheduler, siehe
oben). Von Hand: `php artisan baupilot:fetch-mail`.

Sortiert wird wahlweise mit KI oder nur nach Stichwörtern – der
Administrator stellt das je Firma auf der Postfach-Seite um. Die
KI-Sortierung braucht den `ANTHROPIC_API_KEY`; ohne ihn wird immer nach
Stichwörtern sortiert. Eigene Regeln (Absender oder Wort → Kategorie)
pflegen Administrator und Büro unter Startseite → „Eigene Regeln"; sie
gelten in beiden Fällen zuerst.

E-Mails werden Kunden und Lieferanten automatisch zugeordnet: über die
E-Mail-Adressen in den Stammdaten (Kunde, Ansprechpersonen, Lieferant),
über die Firmen-Domain und über den Absendernamen. Was nicht erkannt
wird, ordnet man auf der Startseite von Hand zu – BauPilot merkt sich
den Absender für die Zukunft.

Ebenso werden E-Mails dem laufenden Projekt zugeordnet: über die
Baustellenadresse oder den Projekttitel im Text, über den
Gesprächsverlauf (Antworten folgen der ersten Nachricht), über das
laufende Projekt des Kunden und – mit KI – über deren Einschätzung.
Projekt-E-Mails erscheinen auf der Projektseite und bleiben dort über
die 30 Tage hinaus erhalten. Nach „Jetzt abrufen" sortiert der Queue-Worker
im Hintergrund nach – läuft er nicht, holt es der nächste Morgenabruf
nach.

Läuft der Client-Schlüssel ab, meldet die Startseite den fehlgeschlagenen
Abruf: neuen Schlüssel anlegen (Schritt 5), `MICROSOFT_CLIENT_SECRET`
ersetzen – das Postfach muss nicht neu verbunden werden.

## E-Mail-Versand prüfen

Ohne Anbieter steht `MAIL_MAILER=log` — die tägliche Fristen-Mail landet
dann nur im Log und wird nie zugestellt. Nach dem Eintragen der
SMTP-Zugangsdaten (Brevo oder Mailjet, siehe `.env.example`) prüfen:

```sh
php artisan baupilot:mail-test du@deine-firma.at
```

Der Befehl sagt klar, ob die Nachricht hinausging — und warnt, wenn der
Versand noch auf `log` steht.

## Datei-Uploads (Nginx/PHP-Limits)

Einreichpläne und gescannte Belege sind schnell größer als 1 MB — die
Standardwerte reichen dafür nicht. In Forge (bzw. am Server) setzen:

- Nginx-Site-Konfiguration: `client_max_body_size 50m;` (Standard 1m —
  darüber antwortet Nginx mit 413, bevor die Anwendung etwas sieht)
- PHP (FPM): `upload_max_filesize = 50M`, `post_max_size = 50M`
  (in Forge unter PHP → Max File Upload Size einstellbar)

Das PHP-`memory_limit` muss NICHT erhöht werden: Die Anwendung hebt es
für das Parsen großer CAD-PDFs selbst request-weise an
(`App\Support\Pdf\PdfTextExtractor`).
