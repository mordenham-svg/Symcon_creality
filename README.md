# Creality K2 Plus – IP-Symcon Modul

Liest den Status eines Creality K2 Plus über dessen lokale WebSocket-Schnittstelle
`ws://<IP>:9999` aus – dieselbe Schnittstelle, die auch Creality Print im LAN verwendet.
Root-Zugang oder Moonraker sind nicht nötig.

**Das Modul ist rein lesend.** Es steuert den Drucker nicht und ändert keine Einstellungen.
Gesendet werden nur die Statusabfrage und die Antwort auf den Heartbeat des Druckers,
ohne die er die Verbindung trennt.

## Variablen

| Variable | Typ | Bedeutung |
|---|---|---|
| Online | bool | Drucker erreichbar und liefert Daten |
| Druckt | bool | Ein Druck läuft gerade (pausiert zählt nicht) |
| Fehler | bool | Fehlercode ≠ 0 oder Druck fehlgeschlagen |
| Restzeit | int (min) | Verbleibende Druckzeit, 0 wenn kein Druck aktiv |
| Voraussichtliches Ende | Zeitstempel | Wann der Druck fertig sein wird |
| Fortschritt | int (%) | Druckfortschritt |
| Status | int | 0 Bereit, 1 Druckt, 2 Fertig, 3 Fehlgeschlagen, 4 Abgebrochen, 5 Pausiert |
| Fehlercode | int | Fehlercode des Druckers (0 = kein Fehler) |
| Datei | string | Name der gedruckten Datei |

## Installation

1. In der Symcon-Konsole unter *Kern-Instanzen → Modules* (bzw. Module Control) folgende URL hinzufügen:
   `https://github.com/mordenham-svg/Symcon_creality`
2. Instanz **Creality K2 Plus** anlegen.
3. IP-Adresse des Druckers eintragen, Port bleibt `9999`.
   Der benötigte *WebSocket Client* wird automatisch angelegt und konfiguriert.

## PHP-Funktionen

| Funktion | Beschreibung |
|---|---|
| `CK2_RequestStatus(int $id)` | Status sofort abfragen |

Beispiel – Benachrichtigung, wenn der Druck fertig ist (Ereignis bei Änderung der Variable *Druckt*):

```php
$instanz = IPS_GetParent($_IPS['VARIABLE']);
if (!GetValue($_IPS['VARIABLE'])) {
    $fehler = GetValue(IPS_GetObjectIDByIdent('Error', $instanz));
    WFC_PushNotification(12345, 'K2 Plus', $fehler ? 'Druck mit Fehler beendet' : 'Druck fertig', '', 0);
}
```

## Hinweise

- Creality dokumentiert die WebSocket-Schnittstelle nicht offiziell. Die Feldnamen stammen aus
  Community-Reverse-Engineering (K1/K2-Serie) und können sich mit Firmware-Updates ändern.
- Im Debug-Fenster der Instanz sind alle empfangenen Nachrichten sichtbar – hilfreich,
  falls ein Wert nicht ankommt.
