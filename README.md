# Claude-Zugang für Contao

Bearbeite deine Contao-Website im Gespräch mit Claude: in Claude Code, der Desktop-App, im Web und auf dem Handy. Das Bundle stellt dafür einen MCP-Server mit eigener Anmeldung bereit. Es braucht keinen Zwischendienst und keine Zugangsdaten in Claude.

*English: This bundle adds an MCP server to Contao 5.3 and 5.7, so you and your editors can edit pages, articles, news, events, FAQs, newsletters, forms, files and tables of other extensions from Claude, always within the Contao permissions of the connected user. The user interface is available in German and English. Tool descriptions and tool messages are German for now; Claude answers in your language.*

> **Beta.** Bisher läuft das Bundle auf einer einzigen Website. Erst auf einer Kopie ausprobieren und regelmäßig sichern. Das Projekt gehört weder zu Contao noch zu Anthropic.

## Was geht
- Seiten, Artikel, Inhaltselemente, Formulare und Formularfelder, Module: anlegen und ändern
- Nachrichten, Termine, FAQ und Newsletter-Entwürfe, wenn die jeweilige Contao-Erweiterung installiert ist
- Tabellen anderer Erweiterungen, sobald du sie freigibst
- Seitenlayouts ändern, Bildtexte pflegen, Fotos per Upload-Link vom Handy schicken
- Bilder, SVG, PDF, Audio, Video und Office-Dokumente übernehmen
- Theme-Elemente aus RockSolid Custom Elements (`rsce_…`) anlegen und ändern
- Ordner anlegen, Dateien und Ordner umbenennen und verschieben, nicht mehr verwendete Dateien löschen
- Mehrere Änderungen auf einmal freigeben (Sammelfreigabe)
- Website prüfen: kaputte interne Links, fehlende Bilder, leere Seiten, fehlende Alternativtexte, abgelaufene Einträge
- Vor dem Löschen sehen, wo ein Eintrag noch verlinkt oder eingebunden ist
- Knopf „Claude“ im Backend und in der Frontend-Vorschau: öffnet ein Gespräch zum gerade bearbeiteten Eintrag
- Suchen, Listen filtern, Vorschaulinks, Datenbanksicherung, frühere Fassungen, Papierkorb

## Was bewusst nicht geht
Benutzer, Mitglieder, Zugriffsschutz, Domains, Templates, freies HTML und PHP, Systemeinstellungen, Empfänger und Absender von Mails, Versand und Empfängeradressen von Newslettern, Einschalten der Datenablage von Formularen, Dateien überschreiben, Ordner löschen.

## Schutz
- Verbinden können sich nur Administratoren und Benutzer, denen du es erlaubst, mit Zwei-Faktor-Anmeldung und nur über die Claude-Apps und Claude Code.
- Claude kann nie mehr als der verbundene Benutzer: Es gelten seine Seiten- und Dateifreigaben, erlaubten Module, Felder und Elemente. Schreiben, Veröffentlichen und Löschen lassen sich zusätzlich einzeln erlauben.
- Neues ist unsichtbar. Nur bei Tabellen anderer Erweiterungen ohne eigenes Veröffentlichungsfeld geht das nicht, dort braucht schon das Anlegen eine Freigabe.
- Ändern, Veröffentlichen, Verschieben, Löschen und das Laden fremder Dateien laufen in zwei Schritten: erst eine Vorschau (alt/neu), dann die Ausführung mit einem Code, der nur für genau diese Änderung gilt.
- Eine Sammelfreigabe gilt für genau die gezeigte Liste und wird ganz oder gar nicht ausgeführt. Löschen, Wiederherstellen und das Laden fremder Dateien bleiben einzeln.
- Löschen lassen sich nur Dateien, die nirgends mehr verwendet werden.
- Jede Änderung an Inhalten ist eine Contao-Version, erkennbar an „(Claude)“ hinter dem Benutzernamen.
- Protokoll unter System > Claude-Protokoll: wer wann was über Claude geändert hat oder ändern wollte, 180 Tage lang, ohne Inhalte.
- Not-Aus im Backend unter System > Claude-Zugang.

**Grenze:** Der Server kann nicht prüfen, ob wirklich ein Mensch zugestimmt hat. Lass deshalb in Claude für ändernde Werkzeuge „Immer fragen“ eingestellt.

## Voraussetzungen
Contao 5.7 (ab 5.7.19) oder 5.3 (ab 5.3.56), also beide unterstützten LTS-Fassungen, jeweils als Managed Edition. PHP ab 8.2 mit GD, eine öffentlich erreichbare Website mit https. Contao 4.13 und 5.4 bis 5.6 werden bewusst nicht unterstützt: Für sie sind Sicherheitslücken bekannt, die nur noch in 5.3 und 5.7 behoben werden (Stand Dezember 2026). Composer verweigert ihre Neuinstallation deshalb von sich aus.

## Installation
Das ZIP-Paket (`contao-claude-mcp-bundle-….zip`) liegt unter [Releases](https://github.com/AndiMb/contao-claude-mcp-bundle/releases). Bitte nicht „Source code“ nehmen, dort fehlt die Versionsnummer.

**Contao Manager:** ZIP-Paket unter Pakete hochladen, Änderungen anwenden (nicht „Pakete aktualisieren“), Datenbank aktualisieren.

**Composer:** ZIP in einen Ordner auf dem Server legen und diesen als Paketquelle eintragen:
```
composer config repositories.claude-mcp artifact /pfad/zum/ordner
composer require andimb/contao-claude-mcp-bundle
vendor/bin/contao-console contao:migrate
```

Danach weiter mit der [Anleitung](docs/ANLEITUNG.md): verbinden, einstellen, Fehler beheben.

## Entwicklung
```
bash tests/mcp-docker/start.sh full      # Wegwerf-Contao auf http://localhost:8099
pip install -r tests/requirements.txt
python -I -m pytest tests/test_mcp.py tests/test_rights.py
CONTAO=5.3 PHP=8.2 PORT=8098 bash tests/mcp-docker/start.sh full   # zweites Contao daneben
PORT=8098 python -I -m pytest tests/test_mcp.py tests/test_rights.py
bash tests/mcp-docker/start.sh minimal   # ohne News, Kalender und fremde Erweiterungen
python -m pytest tests/test_minimal.py
bash scripts/build-zip.sh 0.1.0          # Paket für den Contao Manager
```
Der Server nutzt interne Contao-Klassen (`DC_Table`), damit Prüfungen, Versionen und Callbacks wie im Backend laufen. Deshalb ist er auf die beiden LTS-Fassungen 5.3 und 5.7 begrenzt. GitHub führt die Tests bei jeder Änderung und jeden Montag mit dem jeweils neuesten Contao 5.3 und 5.7 aus. Vor einem Contao-Update lohnt ein Blick auf das Ergebnis unter „Actions“. Nach 60 Tagen ohne Aktivität im Repository schaltet GitHub den Wochenlauf ab, dann dort wieder einschalten.

## Lizenz
LGPL-3.0-or-later. Sicherheitslücken bitte wie in [SECURITY.md](SECURITY.md) beschrieben melden.
