# Newsletter für Osteopathie in Balance

## Redaktion

Unter **Inhaltsverwaltung › Newsletter** lassen sich Empfänger suchen, per CSV importieren oder exportieren und mehreren Listen zuordnen. Weitere Listen entstehen im Reiter **Listen**. Die Option **Anmeldung über die Website erlauben** macht eine Liste im Formular auswählbar. Die Standardliste ist immer offen.

**Per CSV entfernen** nimmt alle Adressen einer CSV-Datei von einer gewählten Liste. Vor der Änderung zeigt eine Kontrollseite die Zahl der Treffer. Andere Listen bleiben unberührt, die Einträge bleiben als Nachweis gespeichert. Wer auf keiner Liste mehr steht, gilt als abgemeldet.

Über dem Footer steht auf allen Seiten ein Button, der auf die Newsletter-Seite `/praxis/newsletter` verweist. Das Anmeldeformular selbst ist das Inhaltselement **Newsletter-Anmeldung**. Auf Seiten, die es in der Hauptspalte enthalten, entfällt der Button. Im Inspektor lassen sich Einleitung, Namensfeld und Empfängerliste einstellen. Ohne Listenauswahl gilt die jeweils aktuelle Standardliste.

1. Unter der Seite **Newsletter** vom Typ **Newsletter-Archiv** eine Unterseite vom Typ **Newsletter** anlegen.
2. Betreff, Vorschautext, Unterzeile und Empfängerliste im Inspektor festlegen. Text, Überschriften und Buttons bilden die Ausgabe. Ohne Betreff gilt der Seitentitel. Unter **Anhänge** lassen sich Dateien aus der Medienverwaltung wählen, zusammen höchstens 10 MB. Sie hängen an Testmail und Versand, erscheinen aber nicht auf der Archivseite. Mit dem Einreihen in die Warteschlange steht der Anhang fest.
3. Veröffentlichen. Die Ausgabe ist als Webseite im öffentlichen Archiv lesbar. Die Empfängerliste bestimmt ausschließlich den E-Mail-Versand. Das Versanddatum dient der Anzeige.
4. Im Reiter **Versand** eine Testmail an die eigene Adresse schicken. Links, Inhalt, Empfängerzahl und Liste prüfen. Der Abmeldelink in der Testmail enthält einen Testwert.
5. Mit **Versenden** die Ausgabe in die Warteschlange stellen. Vor jeder Zustellung prüft der Versand erneut die aktive Mitgliedschaft.

Jede Online-Anmeldung erhält einen eigenen Link für genau eine Liste. Ein Klick auf diesen Link aktiviert die Mitgliedschaft: Die Seite sendet die Bestätigung per JavaScript selbst ab, ohne JavaScript erscheint ein Button. Der reine Seitenaufruf bestätigt nichts, damit Link-Prüfungen von Mailprogrammen keine Anmeldung auslösen. Die Abmeldung gilt ebenfalls pro Liste. Der manuelle Eintrag und der CSV-Import versenden keine Bestätigungsmails. Nur mit bereits dokumentierter Einwilligung als bestätigt markieren.

## Inbetriebnahme

Aus dem Projektverzeichnis mit dem Produktionskontext der Installation ausführen.

```sh
./flow flow:cache:flush --force
./flow doctrine:migrate
./flow resource:publish --collection static
./flow newsletter:lists
```

Der mitgelieferte Neos-Inhalt enthält das Archiv unter `/newsletter`. Bei einer bestehenden Installation ohne Archiv einmal eine Seite vom Typ **Newsletter-Archiv** mit dem Pfadsegment `newsletter` unter der Startseite anlegen, im Menü verbergen und das Formular als Inhalt einfügen. Die bestehende Website dafür nicht neu importieren.

Vor dem ersten Versand die öffentliche Adresse unter `OsteopathieInBalance.Site.newsletter.baseUri`, den Absender und den Mailtransport von Neos.SymfonyMailer prüfen. Die Voreinstellung verwendet `https://www.osteopathie-in-balance.com/` und `newsletter@osteopathie-in-balance.com`. Die Anschrift der Mailvorlage stammt aus dem Impressum. Für den Datenschutztext die Speicherung von E-Mail-Adresse, optionalem Namen, Listen, Zeitpunkten und IP-Adressen sowie die Löschfristen berücksichtigen.

Der Newsletter meldet sich per SMTP mit dem Postfach `newsletter@osteopathie-in-balance.com` an (`smtp.ionos.de`, Port 465, TLS). Dafür das Passwort des Postfachs auf dem Server in `Configuration/Production/Settings.yaml` ergänzen und den Cache leeren. Es gehört nicht ins Git. Ohne Passwort gilt der Mailtransport von Neos.SymfonyMailer. Das Kontaktformular verwendet immer diesen.

```yaml
OsteopathieInBalance:
  Site:
    newsletter:
      smtp:
        password: 'PASSWORT_DES_POSTFACHS'
```

Die folgenden Cronjobs verwenden das Projektverzeichnis als Arbeitsverzeichnis. Pro Durchlauf werden bis zu 50 Mails je Ausgabe versendet, insgesamt höchstens `hourlyLimit` pro Stunde (Voreinstellung 40). IONOS erlaubt je nach Alter des Postfachs 50 (bis 7 Tage), 100 (8 bis 14 Tage), 400 (15 bis 30 Tage) und danach 500 Mails pro Stunde. Der Wert lässt sich unter `OsteopathieInBalance.Site.newsletter.hourlyLimit` anpassen und sollte darunter bleiben, weil Bestätigungs- und Testmails dasselbe Postfach nutzen. Meldet das Postfach trotzdem „send limit exceeded“, bleiben die restlichen Mails in der Warteschlange. Fehlgeschlagene Mails lassen sich im Reiter **Versand** mit **erneut versuchen** wieder einreihen, ohne dass andere Empfänger die Mail doppelt bekommen. Der zweite Job entfernt offene Anmeldungen nach 14 Tagen und abgemeldete Einträge nach drei Jahren. Beide Fristen und die Paketgröße stehen in der Newsletter-Konfiguration.

```cron
*/5 * * * * FLOW_CONTEXT=Production ./flow newsletter:dispatch
15 3 * * * FLOW_CONTEXT=Production ./flow newsletter:cleanup
```

## Lokale Prüfung

Im Kontext `Development/Docker` gehen Nachrichten an MailHog. Bei abweichendem Host-Port in `Configuration/Development/Docker/Settings.Newsletter.yaml` die öffentliche `baseUri` anpassen. Die interne `renderBaseUri` bleibt auf Port 8081. Die Befehle laufen im Neos-Container.

```sh
bin/phpunit --do-not-cache-result --bootstrap Packages/Libraries/autoload.php DistributionPackages/OsteopathieInBalance.Site/Tests/Unit
./flow newsletter:list
./flow newsletter:stats
```
