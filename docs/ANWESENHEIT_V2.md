# Bewohneranzeige V2 – Stand 0.9.0 / Build 207 (Entwicklungsstand)

## Wirkung

- Bestehende Instanz #32969 und alle sieben Variablen bleiben erhalten.
- Zwei unabhängige Anzeigeentscheidungen aus den bisher verifizierten persönlichen WLAN-/SSID-Quellen und der lokalen Änderung des jeweiligen Zuhause-Zonenbooleans. Ein gemeinsamer App-Zeitstempel aus anderen Zonen ist keine neue Zuhause-Meldung.
- Frisches Heim-/Firmen-WLAN kann den Bewohnerstatus bestätigen; alter iPhone-SSID-Wert alleine niemals. Ein neuer OUT plus WLAN AUS und verlorener letzter Heimkontakt (>5 min), ohne neueres Heim-/Firmen-WLAN, kann ein **wahrscheinliches Handy-Abwesenheitsindiz** ergeben. OUT muss zunächst mindestens 2 min stabil sein; bisher unkorrelierte OUT-Ereignisse älter als 6 h werden nie neu aktiviert.
- Carina: wenn der eigene HOME-Zonenboolean noch IN meldet, zählt zusätzlich ein strikt quellengeprüftes, neueres Paar von OUT-Änderungen der beiden vorhandenen Geofency-Torzonen 450/550 m (IDs #17214/#59214, historische Objektnamen Tore 300m/500m). Reihenfolge 450→550, auch gleiche Sekunde, maximal 600 s dazwischen, plus verifiziertes fehlendes Heim-WLAN. Eigener oder fremder Pkw, Beifahrerin oder Fußweg: Bluetooth, Torbewegung und Push-Freigabe sind keine Voraussetzung und keine Identitätsbeweise. Ein späteres IN in einer Torzone hebt diesen Ersatz-OUT auf, belegt aber nicht Zuhause. Ein tatsächlicher HOME-OUT behält seine eigenständige Bedeutung. Keine historische Replay-Aktivierung.
- Ein bereits korreliertes OUT bleibt auch nach Neustart an die exakt beobachteten Geofence- und WLAN-Quellen gebunden. IN bzw. neuere WiFi-Beobachtung verdrängt OUT, Quellkonflikt/ungültige Quelle führt ggf. zu Unklar. HOME und WORK bleiben positive frische Gerätehinweise, nicht menschlich gesicherte Orte.
- Native Kachel, HTML-Kachel, Statusstrings und Bericht benutzen dieselbe Entscheidung. Das Attribut ResidentDecisionV2 speichert maximal 96 Status-/Grundwechsel (Zeitpunkt, Bewohner, Entscheidungsgrund); kein dauerhaftes Schreiben bei unveränderten Entscheidungslagen. Vollständige Rohsignalarchivierung bleibt ein gesonderter Arbeitsschritt.
- Keine Alarm-, Tor-, P03-/P05-, LCN-, WebHook- oder anderen Moduländerungen. PresenceDetected bleibt die bisherige unabhängige Sicherheits-/Kontextlogik. P03-Hinweise bleiben anonym. Fahrzeug-OUT/IN darf erst nach Prüfung einer dokumentierten, personengebundenen Schnittstelle berücksichtigt werden. GPS-Rohkoordinaten, Secrets und Fahrprotokolle werden nicht gelesen.

## Abnahme auf der echten SymBox (nach bestandener CI)

1. Vor dem Update sichern; bestehende Modulversion 0.8.125 als Rückfallversion behalten. Keine automatischen Änderungen an Kamera-/Alarmeinstellungen vornehmen.
2. V2-Kacheln mit beiden Handys im WLAN prüfen. Bisherige Gates, WLED und sämtliche Alarm-/Fremdsteuerung bleiben unverändert.
3. Carina verlässt alleine das Zuhause, WLAN AUS und ein echtes Geofence-OUT. Torzone darf danach aktualisiert werden: V2-Zonenquellenzeit bleibt die eigene HOME-Änderung. Johannes bleibt unabhängig zuhause. Nach WLAN-Grace/Abgleich soll Carina Abwesend (Indizien) sein; keine Alarmfreigabe.
4. Zusätzlich Carina als Beifahrerin im Fahrzeug einer anderen Person testen (eigener Pkw bleibt zuhause). Mit HOME-Zone noch IN muss die geordnete Torzonen-Abfahrt plus WLAN-Verlust nach der Karenzzeit individuell Abwesend ergeben; Rückkehr in eine Torzone beendet nur die Ersatz-OUT-Aussage. Carina kehrt zurück: HOME erst aus frischem Heim-WLAN; eine neuere positive Beobachtung invalidiert das alte OUT, auch nach erneutem WLAN-Ausfall; die zweite Person bleibt unverändert.
5. Analog Johannes nach Reparatur/Qualifikation seines aktuell seit Oktober veralteten HOME-Geofence. Solange die Quelle keine gültige Abreise liefert, ist ein unbekannter Standort ehrlich Unklar; nicht aus Torbewegung allein Abwesend schlussfolgern.
6. Ein Handy im Schlaf/Flugmodus ohne OUT, gemischte Signale und ein fehlender Geofence: kein erfundenes Abwesend. Firmen-WLAN unverändert prüfen.
7. Testbericht #32969 speichern; bei V2-Zustandswechseln Journal prüfen. Kein aktives Betätigen von Toren oder Alarm durch die Diagnose.
8. Erst nach echter Abnahme weitere Quellenintegration (Hilux, Kamera-OUT/IN, unterschiedliche Geofence-Zonen, Rohsignalarchivierung) separat prüfen.

Ein Wechsel für den Betrieb darf nicht allein aufgrund synthetischer Tests als zuverlässig zertifiziert werden.
