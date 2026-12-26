# Sicherheit

Bitte Sicherheitslücken nicht als öffentliches Issue melden, sondern über „Report a vulnerability“ im Reiter Security dieses Repositorys.

Unterstützt wird jeweils nur die neueste Version.

## Annahmen
- Administratoren und ausdrücklich freigegebene Benutzer können sich verbinden. Für alle gelten ihre Contao-Rechte, beim Lesen wie beim Schreiben. Kann ein Benutzer über Claude mehr als im Backend, ist das eine Sicherheitslücke. Vor einem böswilligen Administrator schützt das Bundle nicht.
- Bei Tabellen anderer Erweiterungen hängt der Schutz davon ab, dass die Erweiterung ihre Rechte in Contao prüft. Der Betreiber gibt solche Tabellen einzeln frei.
- Die Bestätigung einer Änderung durch einen Menschen findet in Claude statt. Der Server erzwingt nur, dass vorher eine Vorschau abgerufen wurde.
- Vorschauen führen die Änderung aus und rollen sie in der Datenbank zurück. Verschickt eine andere Erweiterung beim Speichern Mails oder schreibt Dateien, geschieht das auch bei der Vorschau.
- In der Datenbank liegen nur Prüfsummen der Zugriffsschlüssel. Sie gelten eine Stunde und werden erneuert, nach 180 Tagen ist eine neue Anmeldung nötig.
