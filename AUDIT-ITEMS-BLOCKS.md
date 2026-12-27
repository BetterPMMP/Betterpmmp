# BetterPMMP – Prüfung aller Items und Blöcke (Stand 5.92)

Aus dem Code ermittelt: welche Blöcke und Items der Bedrock-Palette, die BetterPMMP zusätzlich zu PocketMine
registriert, eigenes Verhalten haben und welche nur da sind (man kann sie halten, setzen und lagern, mehr nicht).
„Eigenes Verhalten“ heißt: programmiert und in Simulationen geprüft, meist noch nicht mit einem echten Client.

Was PocketMine selbst schon kennt (Werkzeuge, Essen, Tränke, Redstone, Erze, Holz, Öfen …), ist hier nicht
einzeln aufgeführt. Die Ergänzungen dazu stehen in `VANILLA-PARITY.md`.

## Blöcke ohne eigenes Verhalten

| Block | Warum |
|---|---|
| Tafel, Kamera | Blöcke der Education Edition; ihre Bedienung fehlt |
| Veralteter Amboss, veraltete Purpurblöcke, `disc_press` | technische oder veraltete Einträge des Spiels, in Vanilla nicht erhältlich |
| Tropfsteinblock, Pappelbretter | einfache Baublöcke, in Vanilla ebenfalls ohne Funktion |

## Teilweise

| Block oder Item | Was noch fehlt |
|---|---|
| Pilzblöcke, Pilzstiel | Riesenpilze der Welt stimmen; von Hand gesetzte Blöcke verbinden ihre Seiten nicht |
| Puzzleblock | Setzen, Drehen und Menü sind da und die Werte werden gespeichert. Die Feldnamen für das Menü sind bei Bedrock nicht dokumentiert und ungetestet. Eigene Bauteile lassen sich damit noch nicht zusammensetzen |
| Schwefelwürfel | Die Blockarten für `slow_flat`, `slow_sliding` und `sticky` sind nirgends beschrieben und fehlen; die Flugbahnen sind angenähert |
| Glühwürmchenbusch | Partikel zeichnet der Client, vom Server kommt nichts dazu |
| Dünnes Eis der Eishöhlen (`brittle_ice`) | steht nicht in den Spieldaten von Protokoll 2259, mit denen wir bauen; Spalten sind mit normalem Eis bedeckt |

## Neu in 5.92

| Block oder Item | Verhalten |
|---|---|
| Tropfstein | hängt oder steht, je nachdem wo man ihn setzt; Dicke passt sich an, Spitzen verwachsen, ein Dreizack zerbricht ihn |
| Schwefelspitze, Eiszapfen | wie Tropfstein; Schwefelspitzen wachsen unter Schwefel, Eiszapfen unter Packeis, sie schmelzen bei Licht, Magma und im Nether |
| Eiskristall | wächst an jeder vollen Fläche, Lichtstärke 4 |
| Regalpilz | an Seitenflächen, Knochenmehl macht ihn groß, federt und halbiert Fallschaden |
| Roter Strauch | braucht Erde, Knochenmehl verbreitet ihn, Komposter nimmt ihn |
| Moosteppich, blasser Moosteppich | brauchen Halt, der blasse klettert an Wänden hoch |
| Sculk-Ader | bis zu sechs Seiten in einem Block, nur mit Behutsamkeit |
| Erlauben-, Verweigern-, Grenzblock | regeln, wo Spieler bauen und gehen dürfen; Operatoren sind ausgenommen |
| Kupfertruhe | wachsen und abkratzen beim Schleichen |
| Potenter Schwefel | Geysire laufen nach einem Neustart weiter |
| Lore mit Befehlsblock | führt ihren Befehl auf einer aktiven Aktivierungsschiene aus, bearbeitbar für Operatoren |
| Eimer mit Schwefelwürfel | fangen und aussetzen, der geschluckte Block bleibt erhalten |
| Befehlsblöcke, Strukturblock, Puzzleblock, Erlauben/Verweigern/Grenze | per `/give` erhältlich, nur Operatoren setzen und bauen sie ab |
| Leuchtkraft | Zusatzblöcke leuchteten fast alle mit Stufe 15, jetzt mit ihrem eigenen Wert (Sculk-Katalysator 6, Glühwürmchenbusch 2) |

## Früher erledigt

Bündel, Nautilus-Rüstungen, Töpferscherben am Krug, Bannermuster am Webstuhl, Schmiedevorlagen, Regale, Crafter,
Tresor und Prüfungsspawner, Sculk-Sensor, -Kreischer und -Katalysator, Befehlsblöcke, Strukturblock, Kolben,
Beobachter, Knarzherz, verdächtiger Sand und Kies, Schildkröteneier, Gerüst, Pulverschnee, Seetang und Seegras,
Kupfertruhen und -statuen, Setzlinge von Kirsche, Blasseiche und Pappel, Laubstreu, Wildblumen und Büsche.

## Was diese Prüfung nicht abdeckt

- Ob Zeiten und Zufallswerte genau dem offiziellen Server entsprechen. Dafür braucht es Vergleiche im Spiel.
- Die Blöcke und Items aus PocketMine selbst im Detail.
- Wie Java-Spieler die neuen Blöcke und den Schwefelwürfel sehen.
