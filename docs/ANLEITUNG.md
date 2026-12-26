# Anleitung

## Verbinden
1. **Zwei-Faktor-Anmeldung einschalten:** im Backend im Benutzermenü unter „Sicherheit“. Ohne sie verweigert der Server die Verbindung.
2. **Adresse nachsehen:** Backend, System, „Claude-Zugang“. Sie lautet `https://deine-domain/claude-mcp`.
3. **Claude-Apps:** auf claude.ai unter Einstellungen > Connectors „Add custom connector“ wählen, Adresse eintragen, „Connect“, bei Contao anmelden und zustimmen. Client-ID und Secret bleiben leer. Der Connector gilt danach auch in der Desktop- und Handy-App.
4. **Claude Code:** `claude mcp add --transport http contao https://deine-domain/claude-mcp`, dann `/mcp` öffnen und anmelden.

Zum Ausprobieren: „Zeig mir die Übersicht der Website.“

## Mehrere Änderungen auf einmal
„Ändere den Termin auf allen drei Seiten und zeig mir alles zusammen.“ Claude legt dann bis zu 25 Änderungen als eine Liste vor. Mit einem Ja werden alle ausgeführt. Scheitert eine, bleibt alles beim Alten. Ändert jemand vorher einen der Einträge, ist eine neue Vorschau nötig.

Bündeln lassen sich Textänderungen, Veröffentlichen und Ausblenden, Verschieben und Bildtexte. Neues legt Claude vorher unsichtbar an. In langen Texten zeigt die Liste nur die geänderte Stelle; Weggelassenes ist gleich geblieben und mit „…“ markiert.

## Theme-Elemente
„Ändere in den Boxen auf der Startseite die zweite Überschrift in Sommerkonzert.“ Das gilt für alle Elemente, die ein Theme über RockSolid Custom Elements mitbringt, z. B. Boxen, Icon-Links oder Zitate. Die Vorschau nennt nur die geänderten Angaben, z. B. `rsce.boxes.1.headline`; gezählt wird ab 0. Alles andere im Element bleibt, wie es ist. Module eines Themes erscheinen oft auf jeder Seite, eine Änderung wirkt dann überall.

## Bilder und Ordner
„Lege den Ordner Konzert 2027 an, lade die Bilder aus meinem Ordner hoch und mach daraus eine Galerie.“ In Claude Code lädt Claude die Bilder selbst hoch, auf dem Handy bekommst du einen Upload-Link.

- **Verschieben:** Galerien, Bilder und Bildtexte bleiben erhalten. Steht der Pfad fest in einem Text, einem Template oder einer CSS-Datei, lehnt Claude das Verschieben ab und nennt die Stelle.
- **Löschen:** nur Bilder und PDF, die nirgends mehr verwendet werden, auch nicht in unsichtbaren Inhalten. Setzt ein Template einen Dateinamen erst aus Teilen zusammen, erkennt die Prüfung das nicht.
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

`extra_fields` und `extra_types` lehnen die bekannten heiklen Felder und Arten des Contao-Kerns ab (Rechte, Mitgliederdaten, freier Code, Mailversand). Für Felder anderer Erweiterungen gibt es diese Prüfung nicht: Gib nur frei, dessen Wirkung du kennst. Welche gefüllten Felder eines Eintrags gesperrt sind, nennt `get_item` unter `nur_im_backend`.

`require_two_factor: false` ist nur für lokale Testsysteme gedacht.

Ohne weitere Einstellung sind freigegeben: übliche Inhaltsfelder des Contao-Kerns, RockSolid Slider und Columns sowie die Lead-Zuordnung einzelner Formularfelder. Dazu kommen Elemente aus RockSolid Custom Elements (`rsce_…`) als Inhaltselemente und Module. Gesperrt bleiben darin Felder für freien Code; Elemente mit Feldern für Passwörter oder Uploads und eigene Formularfelder (`rsce_…` in Formularen) lassen sich nur im Backend bearbeiten.

**Hinter einem Proxy oder Loadbalancer** muss Contao ihn über die Umgebungsvariable `TRUSTED_PROXIES` kennen. Sonst erkennt es https nicht, und alle Besucher zählen als eine Adresse.

## Wenn etwas nicht geht
| Meldung | Ursache |
|---|---|
| 404 unter `/claude-mcp` | Die Domain steht in keinem Startpunkt, die Seite läuft ohne https oder der Not-Aus ist aktiv. Hinter einem Proxy fehlt vermutlich `TRUSTED_PROXIES`. |
| „Zwei-Faktor-Anmeldung fehlt“ | Schritt 1 nachholen. |
| Anmeldung klappt, danach immer 401 | Vermutlich reicht der Webserver den `Authorization`-Header nicht an PHP weiter. |
| Verbindung getrennt | Nach einer Änderung von Passwort oder zweitem Faktor ist das gewollt, einfach neu verbinden. |
| „Unerwarteter Fehler“ mit Kennung | Die Kennung im Log unter `var/logs` suchen. |

## Not-Aus
Im Backend unter System > „Claude-Zugang“ einzelne Verbindungen trennen oder alles abschalten. Ohne Backend: die Datei `var/claude-mcp.disabled` anlegen. Schon verschickte Vorschaulinks bleiben bis zu 24 Stunden gültig, denn sie kommen von Contao selbst.

## Entfernen
Bundle im Contao Manager entfernen und die Datenbank aktualisieren. Dabei wird die Tabelle `tl_claude_mcp` gelöscht; Inhalte sind nicht betroffen.
