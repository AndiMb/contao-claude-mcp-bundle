# Anleitung

## Verbinden
1. **Zwei-Faktor-Anmeldung einschalten:** im Backend im Benutzermenü unter „Sicherheit“. Ohne sie verweigert der Server die Verbindung.
2. **Adresse nachsehen:** Backend, System, „Claude-Zugang“. Sie lautet `https://deine-domain/claude-mcp`.
3. **Claude-Apps:** auf claude.ai unter Einstellungen > Connectors „Add custom connector“ wählen, Adresse eintragen, „Connect“, bei Contao anmelden und zustimmen. Client-ID und Secret bleiben leer. Der Connector gilt danach auch in der Desktop- und Handy-App.
4. **Claude Code:** `claude mcp add --transport http contao https://deine-domain/claude-mcp`, dann `/mcp` öffnen und anmelden.

Zum Ausprobieren: „Zeig mir die Übersicht der Website.“

## Ausprobieren ohne Anmeldung
Mit `test_keys: true` in den Einstellungen bietet die Seite „Claude-Zugang“ einen Testschlüssel an, z. B. für Claude Code oder den MCP Inspector. Er gehört zum eigenen Konto, gilt 7 Tage, wird nur einmal angezeigt und lässt sich wie jede Verbindung trennen. Für den Alltag ist die normale Anmeldung sicherer, deshalb ist die Möglichkeit von selbst aus.

## Redakteure freigeben
Administratoren können Claude immer verbinden. Für alle anderen setzt du in der **Benutzergruppe** (oder im Benutzer) unter „Claude-Zugang“ Häkchen:

| Recht | Erlaubt |
|---|---|
| Claude verbinden und Inhalte lesen | Grundlage, ohne sie gelten auch die anderen nicht |
| Anlegen und ändern | Neues bleibt unsichtbar |
| Veröffentlichen und ausblenden | dazu Anzeigezeitraum sichtbarer Einträge und Umzüge, die etwas sichtbar oder unsichtbar machen |
| Löschen | nur Einträge, die schon ausgeblendet sind |

Dazu gelten alle übrigen Contao-Rechte des Benutzers: Seitenfreigaben, Archive und Kalender, Module, erlaubte Felder und Inhaltselemente, Dateifreigaben und Dateirechte. Was jemand im Backend nicht sieht, sieht auch Claude nicht. Entziehst du ein Recht, wirkt das sofort, auch bei bestehenden Verbindungen.

Darf jemand das Feld „Unsichtbar“ in Contao nicht bearbeiten, kann Claude Neues nur dort anlegen, wo ein übergeordneter Eintrag noch unveröffentlicht ist.

Redakteure finden „Claude-Zugang“ in ihrem Benutzermenü oben rechts und sehen dort nur ihre eigenen Verbindungen. Datenbanksicherungen brauchen das Modul „Systemwartung“, öffentliche Vorschaulinks das Modul „Vorschau-Links“.

## Knopf „Claude“
In der Kopfzeile des Backends und unten in der Frontend-Vorschau öffnet der Knopf ein neues Gespräch auf claude.ai. Die Frage enthält schon, welcher Eintrag gemeint ist, aber nur Art und Nummer, keine Inhalte. Besucher sehen den Knopf nicht. `claude_button: false` schaltet ihn ab.

## Mehrere Änderungen auf einmal
„Ändere den Termin auf allen drei Seiten und zeig mir alles zusammen.“ Claude legt dann bis zu 25 Änderungen als eine Liste vor. Mit einem Ja werden alle ausgeführt. Scheitert eine, bleibt alles beim Alten. Ändert jemand vorher einen der Einträge, ist eine neue Vorschau nötig.

Bündeln lassen sich Textänderungen, Veröffentlichen und Ausblenden, Verschieben und Bildtexte. Neues legt Claude vorher unsichtbar an. In langen Texten zeigt die Liste nur die geänderte Stelle; Weggelassenes ist gleich geblieben und mit „…“ markiert.

## Theme-Elemente
„Ändere in den Boxen auf der Startseite die zweite Überschrift in Sommerkonzert.“ Das gilt für alle Elemente, die ein Theme über RockSolid Custom Elements mitbringt, z. B. Boxen, Icon-Links oder Zitate. Die Vorschau nennt nur die geänderten Angaben, z. B. `rsce.boxes.1.headline`; gezählt wird ab 0. Alles andere im Element bleibt, wie es ist. Module eines Themes erscheinen oft auf jeder Seite, eine Änderung wirkt dann überall.

## Tabellen anderer Erweiterungen
Claude sieht Tabellen anderer Erweiterungen erst, wenn du sie unter `tables` freigibst. Sie können persönliche Daten enthalten, deshalb geschieht das nicht von selbst. Welche es auf deiner Website gibt, steht auf der Seite „Claude-Zugang“.

Aufbau, Pflichtfelder und Reihenfolge liest der Server aus der Erweiterung selbst. Prüfungen und Rechte der Erweiterung laufen wie im Backend. Passwörter, Schlüssel, Bankdaten und Felder mit eigener Eingabemaske bleiben gesperrt. Unterstützt werden Tabellen, die über den üblichen Contao-Treiber (`DC_Table`) in einem Backend-Modul bearbeitet werden. Kennt eine Tabelle kein Veröffentlichen, zeigt Claude schon vor dem Anlegen eine Vorschau.

## FAQ und Newsletter
Häufige Fragen bearbeitet Claude wie Nachrichten. Newsletter legt Claude nur als Entwurf an. Versand, Absender und Verteiler bleiben im Backend, und von Empfängern sieht Claude nur die Anzahl.

## Bilder und Ordner
„Lege den Ordner Konzert 2027 an, lade die Bilder aus meinem Ordner hoch und mach daraus eine Galerie.“ In Claude Code lädt Claude die Bilder selbst hoch, auf dem Handy bekommst du einen Upload-Link.

- **Verschieben und umbenennen:** geht mit Dateien und ganzen Ordnern. Galerien, Bilder und Bildtexte bleiben erhalten. Steht der Pfad fest in einem Text, einem Template oder einer CSS-Datei, lehnt Claude das Verschieben ab und nennt die Stelle.
- **Erlaubte Dateien:** Bilder, SVG, PDF, Audio, Video und Office-Dokumente, soweit ihre Endung in den Contao-Einstellungen zum Hochladen erlaubt ist. Aus SVG werden Skripte und Verweise nach außen entfernt.
- **Löschen:** nur Dateien, die nirgends mehr verwendet werden, auch nicht in unsichtbaren Inhalten. Setzt ein Template einen Dateinamen erst aus Teilen zusammen, erkennt die Prüfung das nicht.
- **Zurückholen:** Gelöschte Dateien liegen 30 Tage unter `var/claude-mcp-trash/`. Von dort holt sie der Betreiber per SSH oder FTP zurück; Bildtexte müssen neu eingetragen werden. Endgültig entfernt werden sie beim nächsten Löschen nach Ablauf der Frist. Wer eine Datei sofort ganz entfernen muss, löscht sie dort selbst. Verkleinerte Fassungen unter `assets/images/` bleiben wie beim Löschen im Backend liegen, bis der Bildcache geleert wird.

## Formulare und Bestätigungsmails
„Kopiere das Anmeldeformular und die Bestätigungsmail für 2027 und passe die Fristen an.“ Die Kopie einer Benachrichtigung behält Empfänger und Absender, ihre Nachrichten sind zunächst nicht veröffentlicht. Danach ändert Claude Betreff und Text und ordnet sie dem Formular zu. Empfänger, Absender, Anhänge und die Mails zu Anmeldung, Passwort und Newsletter lassen sich nur im Backend ändern.

Speichert ein Formular seine Eingaben in einer Tabelle, kann Claude nur Tabellen auswählen, die unter `form_tables` stehen. Die Tabelle selbst legt Claude nicht an.

## Website prüfen
„Prüfe die Website“ oder „Prüfe die Seite Aktuelles mit allen Unterseiten“. Claude nennt dann:
- **Fehler:** Links auf Seiten, Artikel, Nachrichten, Termine oder Dateien, die es nicht gibt oder die nicht veröffentlicht sind; fehlende Bilder; sichtbare Seiten ohne sichtbaren Artikel
- **Hinweise:** Bilder ohne Alternativtext, Einträge mit abgelaufenem Anzeigezeitraum

Geprüft wird nur, was Besucher sehen. Links auf andere Websites werden nur gezählt. Elemente anderer Erweiterungen, Module, Templates und Formulare werden nicht geprüft. Bei Adressen wie `/aktuelles/alter-beitrag` erkennt die Prüfung nur, ob es die Seite gibt, nicht den Beitrag. Weiterleitungen, die nur im Webserver eingetragen sind, kennt sie nicht.

## Einstellen
Alles ist freiwillig. Die Einstellungen stehen in `config/config.yaml`. Nach einer Änderung den Cache leeren.

```yaml
contao_claude_mcp:
    # Feste Adresse. Nötig, wenn nur eine von mehreren Domains gelten soll.
    # Ohne Angabe gelten alle Domains, die in einem Startpunkt eingetragen sind. Ist dort keine
    # eingetragen, gilt jede Domain, über die der Webserver die Website ausliefert.
    base_url: https://www.example.org

    # Name der Website in Claude
    site_name: Musterverein

    # Eigene Hinweise an Claude
    instructions: |
        Nachrichten beginnen mit Ort und Datum.
        Zur deutschen Startseite gibt es eine englische Fassung; bei Änderungen darauf hinweisen.

    # Dürfen Administratoren Claude verbinden? (Standard: ja)
    allow_admins: true

    # Tabellen anderer Erweiterungen freigeben. Ein * ist nur am Ende erlaubt, ein einzelnes * gibt alle frei.
    tables: ['tl_meine_erweiterung', 'tl_verein_*']

    # Befristete Testschlüssel ohne Anmeldung erlauben (Standard: nein)
    test_keys: false

    # Knopf „Claude“ im Backend und in der Vorschau (Standard: ja)
    claude_button: true

    # Ordner, die Claude nicht sieht, z. B. gekaufte Themes
    blocked_folders: [files/mein-theme]

    # Felder weiterer Erweiterungen freigeben
    extra_fields:
        tl_news: [mein_feld]

    # Eigene Tabellen, in die Formulare speichern dürfen. Ein * ist nur am Ende erlaubt.
    form_tables: ['tl_anmeldung_*']

    # Weitere Modul- und Seitenarten freigeben
    extra_types:
        tl_module: [faqlist]
```

Hinweise an Claude lassen sich auch ohne Datei eintragen: im Backend unter „Claude-Zugang“. Beide Texte gelten zusammen.

`extra_fields` und `extra_types` lehnen die bekannten heiklen Felder und Arten des Contao-Kerns ab (Rechte, Mitgliederdaten, freier Code, Mailversand). Für Felder anderer Erweiterungen gibt es diese Prüfung nicht: Gib nur frei, dessen Wirkung du kennst. Welche gefüllten Felder eines Eintrags gesperrt sind, nennt `get_item` unter `nur_im_backend`.

`require_two_factor: false` ist nur für lokale Testsysteme gedacht.

Ohne weitere Einstellung sind freigegeben: übliche Inhaltsfelder des Contao-Kerns, RockSolid Slider und Columns sowie die Lead-Zuordnung einzelner Formularfelder. Dazu kommen Elemente aus RockSolid Custom Elements (`rsce_…`) als Inhaltselemente und Module. Gesperrt bleiben darin Felder für freien Code; Elemente mit Feldern für Passwörter oder Uploads und eigene Formularfelder (`rsce_…` in Formularen) lassen sich nur im Backend bearbeiten.

**Hinter einem Proxy oder Loadbalancer** muss Contao ihn über die Umgebungsvariable `TRUSTED_PROXIES` kennen. Sonst erkennt es https nicht, und alle Besucher zählen als eine Adresse.

## Wenn etwas nicht geht
| Meldung | Ursache |
|---|---|
| 404 unter `/claude-mcp` | Die Domain steht in keinem Startpunkt, die Seite läuft ohne https oder der Not-Aus ist aktiv. Hinter einem Proxy fehlt vermutlich `TRUSTED_PROXIES`. |
| „Zwei-Faktor-Anmeldung fehlt“ | Schritt 1 nachholen. |
| Anmeldung meldet „nicht freigegeben“ | In der Benutzergruppe fehlt das Recht unter „Claude-Zugang“. |
| „gibt es nicht oder dein Contao-Zugang darf es nicht sehen“ | Die Seite, das Archiv oder das Modul ist für diesen Benutzer nicht freigegeben. |
| Anmeldung klappt, danach immer 401 | Vermutlich reicht der Webserver den `Authorization`-Header nicht an PHP weiter. |
| Verbindung getrennt | Nach einer Änderung von Passwort oder zweitem Faktor ist das gewollt, einfach neu verbinden. |
| „Unerwarteter Fehler“ mit Kennung | Die Kennung im Log unter `var/logs` suchen. |

## Protokoll
Unter System > „Claude-Protokoll“ steht jede Änderung über Claude: Zeitpunkt, Benutzer, Programm, Eintrag, betroffene Felder und Ergebnis, auch abgelehnte Versuche. Inhalte stehen nicht darin, die findest du im Versionsverlauf des Eintrags. Nach 180 Tagen werden Einträge gelöscht. Das erledigt der Contao-Cronjob täglich. Andere Benutzer sehen nur eigene Einträge, und nur, wenn ihre Gruppe das Modul freigegeben hat.

## Not-Aus
Im Backend unter System > „Claude-Zugang“ einzelne Verbindungen trennen oder alles abschalten. Ohne Backend: die Datei `var/claude-mcp.disabled` anlegen. Schon verschickte Vorschaulinks bleiben bis zu 24 Stunden gültig, denn sie kommen von Contao selbst.

## Entfernen
Bundle im Contao Manager entfernen und die Datenbank aktualisieren. Dabei werden die Tabellen `tl_claude_mcp` und `tl_claude_mcp_log` und die Rechte unter „Claude-Zugang“ gelöscht; Inhalte sind nicht betroffen.
