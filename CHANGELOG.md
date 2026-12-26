# Änderungen

## 0.4.0 (Beta)
- Formulare: Betreff, Benachrichtigung und Zieltabelle ändern. Als Zieltabelle gehen nur eigene Tabellen, die der Betreiber unter `form_tables` freigibt.
- Notification Center: Benachrichtigungen zu Formularen lesen und kopieren, Betreff und Mailtext ändern. Empfänger, Absender und Anhänge bleiben gesperrt, ebenso die Mails zu Anmeldung, Passwort und Newsletter.
- Behoben: Formulare ließen sich nur mit einer unnötigen Angabe `parent_id` kopieren

## 0.3.1 (Beta)
- Die Feldbeschreibung nennt auch Felder, die erst ein Schalter einblendet, z. B. Bild, Alternativtext und Weiterleitungsziel, jeweils mit der Bedingung
- Der Vorschaulink sagt bei Nachrichten und Terminen mit Weiterleitung, dass er nur das Ziel zeigt. Für Weiterleitungen auf eine feste URL gibt es keinen Link mehr, sondern den Hinweis auf die Seite mit der Liste.

## 0.3.0 (Beta)
- Theme-Elemente aus RockSolid Custom Elements (`rsce_…`) lesen, anlegen und ändern, als Inhaltselement und als Modul. Die Suche, die Website-Prüfung und die Verwendungsprüfung von Dateien berücksichtigen sie ebenfalls.
- Behoben: Eine Bildgröße ließ sich nicht leeren
- Ordner anlegen
- Bis zu 25 Bilder oder PDF auf einmal verschieben; Galerien und Bildtexte bleiben erhalten
- Bis zu 25 nicht mehr verwendete Bilder oder PDF auf einmal löschen; sie bleiben 30 Tage auf dem Server liegen
- Upload-Link: Claude Code kann Bilder vom eigenen Computer darüber selbst hochladen

## 0.2.0 (Beta)
- Sammelfreigabe: bis zu 25 Änderungen in einer Vorschau, mit einem Ja ganz oder gar nicht ausgeführt
- Website-Prüfung: kaputte interne Links, fehlende Bilder, sichtbare Seiten ohne sichtbaren Artikel, fehlende Alternativtexte, abgelaufene Einträge
- Automatische Tests auf GitHub, jede Woche mit dem neuesten Contao 5.7

## 0.1.2
- Klammern und andere Sonderzeichen in der Übersicht richtig anzeigen

## 0.1.1
- Der Contao Manager meldete das Paket fälschlich als unpassend zu Contao 5.7

## 0.1.0 (Beta)
- Erste Fassung als Contao-Bundle
- Domain, Name, Hinweise, gesperrte Ordner, zusätzliche Felder und Arten einstellbar
- Läuft auch ohne News- und Kalender-Erweiterung
- Oberfläche auf Deutsch und Englisch
- Nach unabhängiger Prüfung: Laden fremder Dateien nur noch mit Freigabe, weitere gesperrte Arten, strengere Einstellungen
