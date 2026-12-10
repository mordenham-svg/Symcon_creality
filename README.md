# Creality K2 Plus – IP-Symcon Modul

Bindet einen Creality K2 Plus (Creality OS / Klipper) über dessen lokale
WebSocket-Schnittstelle `ws://<IP>:9999` in IP-Symcon ein – dieselbe Schnittstelle,
die auch Creality Print im LAN verwendet. Root-Zugang oder Moonraker sind nicht nötig.

## Funktionen

**Status (live):** Online, Druckstatus, Dateiname, Fortschritt, Schicht / Schichten gesamt,
Druckdauer, Restzeit, voraussichtliches Ende, Temperaturen (Düse, Druckbett, Bauraum – Ist und Soll),
Lüfter, Geschwindigkeit, Licht, Fehlercode, Modell, Firmware.

**Steuerung (aus WebFront / Kachel-Visualisierung bzw. Skript):**
Pause / Fortsetzen / Abbrechen, Licht, Soll-Temperaturen, Lüfter, Geschwindigkeit, beliebiger G-Code.

## Installation

1. In der Symcon-Konsole unter *Kern-Instanzen → Modules* (bzw. Module Control) folgende URL hinzufügen:
   `https://github.com/mordenham-svg/Symcon_creality`
2. Instanz **Creality K2 Plus** anlegen.
3. IP-Adresse des Druckers eintragen, Port bleibt `9999`.
   Der benötigte *WebSocket Client* wird automatisch angelegt und konfiguriert.

## PHP-Funktionen

| Funktion | Beschreibung |
|---|---|
| `CK2_RequestStatus(int $id)` | Kompletten Status anfordern |
| `CK2_Pause(int $id)` / `CK2_Resume(int $id)` / `CK2_Stop(int $id)` | Druck pausieren / fortsetzen / abbrechen |
| `CK2_SetLight(int $id, bool $on)` | Bauraumlicht schalten |
| `CK2_SetNozzleTemperature(int $id, float $t)` | Soll-Temperatur Düse |
| `CK2_SetBedTemperature(int $id, float $t)` | Soll-Temperatur Druckbett |
| `CK2_SetChamberTemperature(int $id, float $t)` | Soll-Temperatur Bauraum (`M141`) |
| `CK2_SetSpeed(int $id, int $percent)` | Druckgeschwindigkeit (`M220`) |
| `CK2_SetFan(int $id, string $fan, int $percent)` | `ModelFan`, `CaseFan` oder `AuxFan` (`M106 P0/P1/P2`) |
| `CK2_SendGCode(int $id, string $gcode)` | Beliebigen G-Code senden |

Beispiel – Benachrichtigung, wenn der Druck fertig ist (Ereignis auf Variable *Status*):

```php
if (GetValue($_IPS['VARIABLE']) == 2) {
    WFC_PushNotification(12345, 'K2 Plus', 'Druck fertig: ' . GetValueString(IPS_GetObjectIDByIdent('FileName', IPS_GetParent($_IPS['VARIABLE']))), '', 0);
}
```

## Hinweise

- Creality dokumentiert die WebSocket-Schnittstelle nicht offiziell. Feldnamen und Befehle
  stammen aus Community-Reverse-Engineering (K1/K2-Serie) und können sich mit Firmware-Updates ändern.
- Im Debug-Fenster der Instanz sind alle empfangenen und gesendeten Nachrichten sichtbar –
  hilfreich, falls ein Wert nicht ankommt.
- Druckstatus-Werte: 0 Bereit, 1 Druckt, 2 Fertig, 3 Fehlgeschlagen, 4 Abgebrochen, 5 Pausiert.
- Kamera: Der K2 Plus streamt per WebRTC unter `http://<IP>:8000`. Das ist nicht Teil des Moduls,
  lässt sich aber z. B. als Medienobjekt/HTML-Box einbinden.
