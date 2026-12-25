# Sicherheit

Bitte Sicherheitslücken nicht als öffentliches Issue melden, sondern über „Report a vulnerability“ im Reiter Security dieses Repositorys.

Unterstützt wird jeweils nur die neueste Version.

## Annahmen
- Wer sich verbindet, ist Contao-Administrator. Das Bundle schützt vor Versehen, vor eingeschleusten Anweisungen in Texten und vor gestohlenen Schlüsseln, nicht vor einem böswilligen Administrator.
- Die Bestätigung einer Änderung durch einen Menschen findet in Claude statt. Der Server erzwingt nur, dass vorher eine Vorschau abgerufen wurde.
- Vorschauen führen die Änderung aus und rollen sie in der Datenbank zurück. Verschickt eine andere Erweiterung beim Speichern Mails oder schreibt Dateien, geschieht das auch bei der Vorschau.
- In der Datenbank liegen nur Prüfsummen der Zugriffsschlüssel. Sie gelten eine Stunde und werden erneuert, nach 180 Tagen ist eine neue Anmeldung nötig.
