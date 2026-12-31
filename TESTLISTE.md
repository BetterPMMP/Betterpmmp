# BetterPMMP – Testliste

Alles hier ist eingebaut, aber noch nicht auf einem echten Server getestet. Bitte der Reihe nach
ausprobieren und bei jedem Punkt ✅ oder ❌ eintragen. Bei ❌ kurz schreiben, was passiert ist
(Screenshot, Konsolenausgabe).

Für Bedrock **und** Java testen, wo „B/J“ steht.

## Welt

- [ ] Neue Welt (oder neue Chunks) erkunden: Höhlen teilweise mit Wasser gefüllt, flache Wasserspiegel auf verschiedenen Höhen, tief unten Lava-Seen
- [ ] In gefluteten Höhlen läuft kein Wasser in trockene Gänge (keine Wasserfälle aus Wänden)
- [ ] Generieren geht genauso schnell wie vorher (kein Lag beim Fliegen)

## Redstone

- [ ] Repeater Stufe 1–4 schalten unterschiedlich schnell, kurze Impulse werden verlängert
- [ ] Repeater sperren (zweiter Repeater von der Seite) hält den Zustand
- [ ] Takter aus Fackel + Repeater läuft dauerhaft (brennt nicht durch)
- [ ] Fackel, die sich ohne Verzögerung selbst versorgt, brennt durch (Rauch) und geht nach ~8 s wieder an
- [ ] Komparator liest Truhe, Kuchen, Kessel, Komposter, Plattenspieler, Lesepult, Seelenanker, Endportalrahmen
- [ ] Komparator subtrahieren (Klick) funktioniert
- [ ] Observer gibt einen kurzen Impuls
- [ ] Regale mit Redstone: 3 Regale nebeneinander versorgen → eins benutzen tauscht die ganze Hotbar
- [ ] Sculk-Sensor + Komparator zeigt die Frequenz (Schritte 1, Block abbauen 12, setzen 13)
- [ ] Kalibrierter Sculk-Sensor mit Redstone-Signal an einer Seite reagiert nur auf diese Frequenz (welche Seite der Eingang ist, bitte notieren)

## Trichter und Werfer

- [ ] Trichter über Komposter füllt ihn, Trichter darunter holt Knochenmehl
- [ ] Trichter in Braustand: von oben Zutat, von der Seite Lohenstaub und Flaschen, unten kommen Tränke heraus
- [ ] Werfer legt Rüstung an (Spieler/Zombie davor), setzt Boot auf Wasser, Lore auf Schiene

## Bogen und Armbrust (B/J)

- [ ] Bogen schießt normal, voll gespannt mit Kritisch-Partikeln
- [ ] Getränkte Pfeile herstellen (8 Pfeile + Verweiltrank) und verschießen → Wirkung beim Getroffenen
- [ ] Unendlichkeit: normale Pfeile werden nicht verbraucht, getränkte schon
- [ ] Armbrust: laden, schießen, Mehrfachschuss, Durchschuss, Feuerwerk in der Nebenhand

## Tiere

- [ ] Esel/Maultier zähmen, Truhe draufsetzen, Schleichen + Benutzen öffnet das Inventar (B/J)
- [ ] Beim Reiten Inventar-Taste → Tier-Inventar, Sattel herausnehmen/einsetzen
- [ ] Pferd: Rüstung über das Inventar wechseln
- [ ] Lama: mit Weizen/Heu füttern, mit leerer Hand zähmen, Truhe + Teppich, Inventar
- [ ] Tier stirbt → Truhe und Inhalt fallen heraus
- [ ] Nautilus im Ozean finden, mit Kugelfisch zähmen, Sattel, unter Wasser reiten, nicht ertrinken
- [ ] Zombie-Nautilus mit Ertrunkenem im Ozean
- [ ] Wüste nachts: Kamel-Wüstenzombie mit Wüstenzombie (Speer) und Parched
- [ ] Parched brennt nicht am Tag, Pfeile geben Schwäche
- [ ] Wüstenzombie-Treffer macht hungrig
- [ ] Mob stirbt neben Sculk-Katalysator: Sculk breitet sich aus, manchmal wächst ein Sensor

## Neue Blöcke

- [ ] Leuchtfeuer: Pyramide (1–4 Stufen) bauen, Barren/Edelstein bezahlen, Effekt wählen → Effekt für Spieler in der Nähe (B/J)
- [ ] Leuchtfeuer Stufe 4: zweiter Effekt (Regeneration oder Stufe II)
- [ ] Webstuhl: Banner + Farbstoff → Muster; Creeper-Muster nur mit Bannervorlage (B/J)
- [ ] Strukturblock (OP, Kreativ): Speichern, dann woanders Laden; Einstellungen bleiben nach Neustart
- [ ] Nautilus-Rüstung anlegen (Klick oder Tier-Inventar)

## Java-Spieler (J)

- [ ] Steinsäge: Rezeptliste erscheint, Auswahl gibt das richtige Ergebnis, Shift-Klick macht mehrere
- [ ] Crafter: öffnet sich, Felder an-/ausschalten

- [ ] Join mit verschiedenen Versionen (z. B. 1.8.9, 1.12.2, 1.16.5, 1.20.1, neueste)
- [ ] Villager-Handel: Fenster öffnet sich, Angebote stimmen, Klick auf Angebot legt Bezahlung hinein, Shift-Klick handelt mehrfach
- [ ] Amboss, Zaubertisch, Schmiedetisch, Schleifstein, Kartentisch
- [ ] Tier-Inventar (Pferd, Esel, Lama)

## Alte Plugins (API 3)

- [ ] Plugins mit `Entity::createBaseNBT`, `Entity::createEntity`, `Entity::registerEntity` (NPC-, Pet-Plugins)
- [ ] Query-Plugins (`QueryRegenerateEvent::setServerName`, `setPlayerCount` …)

## Ältere Punkte (seit Längerem eingebaut, noch nie getestet)

- [ ] Skelette schießen auf alle Entfernungen und treffen
- [ ] Schmiedetisch für Bedrock (Netherit-Aufwertung, Rüstungsbesätze)
- [ ] Knochenmehl auf Stein/Erde macht Moos, Moosteppich, Azaleen
- [ ] `/structure save` und `/structure load`
- [ ] `/function` mit einer `.mcfunction`-Datei
- [ ] `/tickingarea add` hält einen Bereich geladen
- [ ] 5.91: Drachenkampf im neuen End – Drache fliegt ruhig, landet, speit Atem und Feuerbälle, nach dem Tod kommt kein zweiter
- [ ] 5.92, neue Gebiete: `/locate biome dappled_forest`, `sulfur_caves`, `ice_caves` – sieht alles stimmig aus, läuft es flüssig?
- [ ] 5.92: Schwefelquelle suchen (über Schwefelhöhlen) – der Geysir bricht aus, auch nach einem Neustart
- [ ] 5.92: Schwefelwürfel mit Brettern, Wolle, Blaueis und TNT füttern, schlagen, mit Schere und Eimer nehmen
- [ ] 5.92: Tropfstein und Eiszapfen an die Decke und auf den Boden setzen, Block darüber abbauen
- [ ] 5.92: Regalpilz, roter Strauch, Sculk-Ader und blasser Moosteppich setzen, Knochenmehl benutzen
- [ ] 5.92: `/give @s deny` und `border_block`: ein Spieler ohne Op-Rechte darf dort nicht bauen und nicht durchgehen
- [ ] 5.92: Lore mit Befehlsblock bearbeiten und über eine aktive Aktivierungsschiene fahren
- [ ] 5.92: Puzzleblock im Kreativmodus öffnen, Werte eintragen, schließen, wieder öffnen – noch da?
- [ ] 5.92: Kupfertruhe beim Schleichen mit Honigwabe wachsen und mit der Axt abkratzen
- [ ] 5.92, Java: neue Biome, Schwefelwürfel und neue Blöcke – was wird angezeigt?
- [ ] 5.92, neue Gebiete: `/locate fortress` (im Nether), `stronghold`, `mineshaft`, `ocean_monument`, `desert_pyramid`, `jungle_temple`, `swamp_hut` – alles vollständig?
- [ ] 5.92, neue Gebiete: `/locate ocean_monument` – alle Räume erreichbar, Gold im Kern, drei Älteste Wächter (zwei Flügel, einer oben), Schwammraum mit Loch im Boden
- [ ] 5.92: Dschungeltempel – Faden berühren schießt Pfeile; rechter Hebel an, linker an und aus öffnet das Loch im Boden
- [ ] 5.92: Mine – Truhenloren stehen auf Schienen und haben Beute; Hexenhütte mit Hexe und schwarzer Katze
- [ ] 5.92, neue Gebiete: `/locate woodland_mansion` – drei Stockwerke, Treppe im zweiten Stock führt hoch, Türen passen, Räume ohne Tür sind Geheimräume
- [ ] 5.92: Neuer Spieler: Rezeptbuch zeigt wenig, nach dem ersten Holz kommen Rezepte dazu
- [ ] 5.92: Werkbank bauen – Einblendung oben und Chat-Nachricht; `/achievements` zeigt die Liste
- [ ] 5.92: `/gamerule recipesunlock false` zeigt wieder alle Rezepte
- [ ] 5.92: Mit 1.26.50 oder 1.26.60 joinen – kein Ruckler für die anderen (ab dem zweiten Spieler)
- [ ] 5.92: Kupfergolem bauen (Kupferblock, geschnitzter Kürbis) – er öffnet die Kupfertruhe sichtbar und sortiert in andere Truhen
- [ ] 5.92: Honigwabe, Axt und Schere am Kupfergolem; Rechtsklick auf die Statue wechselt die Pose
- [ ] 5.92: `/place structure village` und `/place structure trial_chambers` – alles steht, Server ruckelt kaum
- [ ] 5.92: `/place feature oak_tree_feature` und `/place feature amethyst_geode_feature ~ ~-20 ~`
- [ ] 5.92: `/music play record.cat 1 3`, `/music volume 0.3`, `/music queue record.11`, `/music stop 3`
- [ ] 5.92: NPC im Kreativmodus antippen (als Operator) – Text und Knöpfe eintragen, im Überlebensmodus antippen und Knopf drücken
- [ ] 5.92: `/dialogue open` mit einer Dialog-Datei; dasselbe mit einem Java-Spieler
- [ ] 5.92: `/aimassist @s set`, `/controlscheme @s set camera_relative`, `/camerashake add @s 1 2`
- [ ] 5.92: `/event entity @e[type=creeper] minecraft:become_charged`; Creeper mit Feuerzeug anzünden
- [ ] 5.92: `/inputpermission set @s jump disabled` sperrt das Springen, `enabled` gibt es wieder frei
- [ ] 5.92: Kolben und Klebekolben schieben und ziehen Blöcke sichtbar gleitend, auch Schleimgebilde
- [ ] 5.92: Truhe mit Inhalt schieben und zurückziehen – alles noch da
- [ ] 5.92: auf Kolben stehen, mit Schleimblock hochschleudern
- [ ] 5.92: Repeater-Schaltung verlassen (weit weg) und zurückkommen – läuft weiter
- [ ] 5.92, Java: Kolben und geschobene Blöcke werden richtig angezeigt
- [ ] 5.92: eigener Block lässt sich geben, setzen, abbauen (richtige Zeit, richtiger Drop) und ist nach Neustart noch da
- [ ] 5.92: eigener Block mit Modell und Drehung schaut zum Spieler, Kollision passt
- [ ] 5.92: Lampe mit `interact: next-variant` schaltet per Rechtsklick um
- [ ] 5.92: eigenes Schwert, eigene Rüstung (am Körper sichtbar), Getränk mit Effekt, Rezepte
- [ ] 5.92: Goblin läuft und schlägt sichtbar animiert, hält das Schwert in der Hand, zwei verschiedene Skins
- [ ] 5.92: Goblin-König zeigt die Bossleiste und schießt Feuerbälle
- [ ] 5.92: Geist ist durchsichtig, fliegt und lässt sich reiten (Blickrichtung steuert, Springen steigt)
- [ ] 5.92: Riesenschnecke mit Apfel zähmen, reiten, mit Schleichen hinsetzen, mit Weizen züchten
- [ ] 5.92: Spawn-Eier eigener Mobs funktionieren, auch auf einem Spawner; Mobs sind nach Neustart noch da
- [ ] 5.92, Java: eigene Blöcke und Items – was wird angezeigt, bleibt die Verbindung stehen?
- [ ] 5.93: `ai-connection` einschalten (Stufe build, nur eine Testwelt), Befehl aus `ai-access.txt` in Claude Code eingeben, ein Haus bauen lassen
- [ ] 5.93: Dabei im Spiel zusehen – kommen die Blöcke an, ruckelt es, stimmt das Licht (Bedrock und Java)?
- [ ] 5.93: `/ai undo` nimmt den Bau zurück, `/ai pause` stoppt mitten im Bauen
- [ ] 5.91: vier Endkristalle auf dem Portal beschwören den Drachen neu, die Säulen stehen wieder
- [ ] 5.91: Gateway führt zu den äußeren Inseln, dort gibt es End-Städte
- [ ] 5.91, neuer Nether: Lavameere, Basaltdelta, Pilzwälder; keine Ruckler beim Fliegen
- [ ] 5.91: Skelett spannt den Bogen, Plünderer und Piglin laden die Armbrust sichtbar
- [ ] 5.91: Katzen, Kaninchen, Lachse, Witherskelette und Babys haben die richtige Größe
- [ ] 5.91: Katze und Ozelot jagen; Schaf grast; Panda, Fuchs und Ziege zeigen ihre Posen
- [ ] 5.91, neue Oberwelt: Bäume und Riesenpilze sehen richtig aus, keine Lava im Wasser
- [ ] 5.91: vier Schwarzeichen-, Fichten- oder Dschungelsetzlinge werden ein Riesenbaum
- [ ] 5.89, neue Welt: erster Start lädt die Baupläne (Konsole ohne Fehler), zweiter Start sofort
- [ ] 5.89: `/locate village`, `/locate pillager_outpost`, `/locate woodland_mansion` – Gebäude vollständig, nicht im Hang
- [ ] 5.89: Bewohner im Dorf, im Außenposten, im Waldanwesen und in der Bastion sind da und stecken nicht fest
- [ ] 5.89: Prüfungskammer – Spawner starten, Tresore gehen auf
- [ ] Bewohner von Strukturen: Shulker in End-Städten, Großwächter im Monument, Hexe in der Hütte
- [ ] Hühnerjockeys (Babyzombie auf Huhn)
- [ ] Betten im Nether/End explodieren
