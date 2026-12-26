# Claude-Zugang für Contao

Bearbeite deine Contao-Website im Gespräch mit Claude: in Claude Code, der Desktop-App, im Web und auf dem Handy. Das Bundle stellt dafür einen MCP-Server mit eigener Anmeldung bereit. Es braucht keinen Zwischendienst und keine Zugangsdaten in Claude.

*English: This bundle adds an MCP server to Contao 5.7, so you can edit pages, articles, news, events, forms and images from Claude. The user interface is available in German and English. Tool descriptions and tool messages are German for now; Claude answers in your language.*

> **Beta.** Bisher läuft das Bundle auf einer einzigen Website. Erst auf einer Kopie ausprobieren und regelmäßig sichern. Das Projekt gehört weder zu Contao noch zu Anthropic.

## Was geht
- Seiten, Artikel, Inhaltselemente, Formulare und Formularfelder, Module: anlegen und ändern
- Nachrichten und Termine, wenn die jeweilige Contao-Erweiterung installiert ist
- Seitenlayouts ändern, Bildtexte pflegen, Bilder und PDF übernehmen, Fotos per Upload-Link vom Handy schicken
- Theme-Elemente aus RockSolid Custom Elements (`rsce_…`) anlegen und ändern
- Ordner anlegen, Bilder und PDF verschieben, nicht mehr verwendete löschen
- Mehrere Änderungen auf einmal freigeben (Sammelfreigabe)
- Website prüfen: kaputte interne Links, fehlende Bilder, leere Seiten, fehlende Alternativtexte, abgelaufene Einträge
- Suchen, Vorschaulinks, Datenbanksicherung, frühere Fassungen, Papierkorb

## Was bewusst nicht geht
Benutzer, Mitglieder, Zugriffsschutz, Domains, Templates, freies HTML und PHP, Systemeinstellungen, Empfänger und Absender von Mails, Einschalten der Datenablage von Formularen, Dateien überschreiben, andere Dateien als Bilder und PDF, Ordner verschieben oder löschen.

## Schutz
- Verbinden können sich nur Contao-Administratoren mit Zwei-Faktor-Anmeldung und nur die Claude-Apps und Claude Code.
- Neues ist immer unsichtbar.
- Ändern, Veröffentlichen, Verschieben, Löschen und das Laden fremder Dateien laufen in zwei Schritten: erst eine Vorschau (alt/neu), dann die Ausführung mit einem Code, der nur für genau diese Änderung gilt.
- Eine Sammelfreigabe gilt für genau die gezeigte Liste und wird ganz oder gar nicht ausgeführt. Löschen, Wiederherstellen und das Laden fremder Dateien bleiben einzeln.
- Löschen lassen sich nur Dateien, die nirgends mehr verwendet werden.
- Jede Änderung an Inhalten ist eine Contao-Version, erkennbar an „(Claude)“ hinter dem Benutzernamen.
- Not-Aus im Backend unter System > Claude-Zugang.

**Grenze:** Der Server kann nicht prüfen, ob wirklich ein Mensch zugestimmt hat. Lass deshalb in Claude für ändernde Werkzeuge „Immer fragen“ eingestellt.

## Voraussetzungen
Contao 5.7 (ab 5.7.19, Managed Edition), PHP ab 8.3 mit GD, eine öffentlich erreichbare Website mit https.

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
python -I -m pytest tests/test_mcp.py
bash tests/mcp-docker/start.sh minimal   # ohne News, Kalender und fremde Erweiterungen
python -m pytest tests/test_minimal.py
bash scripts/build-zip.sh 0.1.0          # Paket für den Contao Manager
```
Der Server nutzt interne Contao-Klassen (`DC_Table`), damit Prüfungen, Versionen und Callbacks wie im Backend laufen. Deshalb ist er auf Contao 5.7 begrenzt. GitHub führt die Tests bei jeder Änderung und jeden Montag mit dem neuesten Contao 5.7 aus. Vor einem Contao-Update lohnt ein Blick auf das Ergebnis unter „Actions“. Nach 60 Tagen ohne Aktivität im Repository schaltet GitHub den Wochenlauf ab, dann dort wieder einschalten.

## Lizenz
LGPL-3.0-or-later. Sicherheitslücken bitte wie in [SECURITY.md](SECURITY.md) beschrieben melden.
