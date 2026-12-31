# AutoLight

Automatisierte Lichtsteuerung für IP-Symcon 9.1 auf Basis von bis zu zwei Bewegungsmeldern, Helligkeitssensoren (Lux), einer Tag/Nacht-Variable sowie einer Zigbee2MQTT-Lampe (`state`). Das Modul bringt eine eigene, responsive HTML-Kachel für die Visualisierung mit.

---

### Inhaltsverzeichnis

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Software-Installation](#3-software-installation)
4. [Einrichten der Instanzen in IP-Symcon](#4-einrichten-der-instanzen-in-ip-symcon)
5. [Statusvariablen und Profile](#5-statusvariablen-und-profile)
6. [WebFront / Kachel-Visualisierung](#6-webfront--kachel-visualisierung)
7. [PHP-Befehlsreferenz](#7-php-befehlsreferenz)

---

### 1. Funktionsumfang

* **Bewegungs- und helligkeitsabhängige Steuerung:** Schaltet die verknüpfte Zigbee2MQTT-Lampe bei erkannter Bewegung ein, sofern es Nacht (`Tag = false`) und dunkel genug (`Lux < LuxThreshold`) ist.
* **Nachlaufzeit (Timer):** Jede neue Bewegung verlängert den Ausschalt-Timer um die konfigurierte Dauer.
* **Tag/Nacht-Automatik:**
  * Bei **Tag** (`Tag = true`) wechselt das Modul automatisch in den **Manuell-Modus** und stoppt einen laufenden Timer.
  * Erst bei **Nacht** (`Tag = false`) **und** unterschrittenem Helligkeitsschwellwert (`min(Lux) < LuxThreshold`) wird automatisch wieder auf **Automatik** geschaltet.
* **Manuelle Übersteuerung:** Manuelles Einschalten bei Dunkelheit deaktiviert die Automatik (ohne dass eingehende Lux-Updates den manuellen Zustand sofort wieder überschreiben). Manuelles Ausschalten aktiviert die Automatik wieder.
* **Moderne HTML-Kachel:** Responsive Glas-Optik auf Teal-Verlauf mit Smart-Bulb-Animation, Timer-Anzeige, direkter Umschaltung (`Auto / Manuell`, `Licht Ein/Aus`) sowie Live-Anzeige beider Bewegungsmelder und Lux-Werte.

---

### 2. Voraussetzungen

* **IP-Symcon:** Version 9.1 oder höher (nutzt `IPSModuleStrict`)
* **Zigbee2MQTT:** Z2M-Instanz mit der Funktion `Z2M_WriteValueBoolean()` und einer `state`-Variable
* **Sensoren / Variablen:**
  * 1–2 Bewegungsmelder (Boolean)
  * 1–2 Helligkeitssensoren / Lux (Integer oder Float)
  * 1 Tag/Nacht-Variable (Boolean, `true` = Tag, `false` = Nacht)

---

### 3. Software-Installation

* Über den **Module Store** oder das **Module Control** in IP-Symcon die Repository-URL hinzufügen bzw. den Modulordner in das `modules`-Verzeichnis von IP-Symcon kopieren.
* Anschließend in IP-Symcon über **Kern-Instanzen → Modules** die Module neu laden.

---

### 4. Einrichten der Instanzen in IP-Symcon

Unter *Instanz hinzufügen* kann die Instanz **AutoLight** angelegt werden.

#### Konfigurationsseite

| Feld / Property | Typ | Beschreibung |
| :--- | :--- | :--- |
| `Motion1ID` | Integer (Variablen-ID) | Erster Bewegungsmelder (Boolean) |
| `Illum1ID` | Integer (Variablen-ID) | Erster Helligkeitssensor in Lux |
| `Motion2ID` | Integer (Variablen-ID) | Zweiter Bewegungsmelder (optional, Boolean) |
| `Illum2ID` | Integer (Variablen-ID) | Zweiter Helligkeitssensor in Lux (optional) |
| `LuxThreshold` | Integer | Schwellwert in Lux (Dunkelheit gilt ab `< LuxThreshold`) |
| `LightInstanceID` | Integer (Instanz-ID) | Zigbee2MQTT-Instanz der zu steuernden Lampe |
| `DayID` | Integer (Variablen-ID) | Tag/Nacht-Variable (`true` = Tag, `false` = Nacht) |
| `Duration` | Integer | Nachlaufzeit des Timers in Sekunden |
| `ManualOverrideEnabled` | Boolean | Aktiviert die automatische Erkennung manueller Eingriffe |

---

### 5. Statusvariablen und Profile

Die Statusvariablen werden automatisch angelegt. Ein Löschen einzelner Variablen kann zu Fehlfunktionen führen.

#### Statusvariablen

| Name | Ident | Typ | Beschreibung |
| :--- | :--- | :--- | :--- |
| Automatik aktiv | `AutoEnabled` | Boolean | Schaltet zwischen Automatik (`true`) und Manuell (`false`) um. Schaltbar. |
| Status | `StatusText` | String | Klartext-Status (z. B. *Manuell (Tag)*, *Bereit (Dunkel)*, *Automatik EIN (Timer läuft)*). |
| Timer Ende (Timestamp) | `TimerEnd` | Integer | Unix-Zeitstempel des geplanten Ausschaltzeitpunkts (`0` = kein Timer aktiv). |

#### Profile

* Es werden keine eigenen benutzerdefinierten Profile angelegt (`AutoEnabled` nutzt das Standardprofil `~Switch`).

---

### 6. WebFront / Kachel-Visualisierung

Das Modul nutzt den Visualisierungs-Typ **HTML-Kachel (`SetVisualizationType(1)`)** mit `module.html`:

* **Obere Leiste:** Anzeige von Tag/Nacht, Helligkeitsstatus und Schwellwert sowie ein klickbares Badge zum Umschalten zwischen **Auto Ein** und **Manuell**. Bei laufendem Automatik-Timer erscheint daneben ein kompaktes Countdown-Badge.
* **Zentrale Smart Bulb:** Ein Klick/Tipp auf die Lampe schaltet die Z2M-Leuchte direkt ein oder aus (`ToggleLight`).
* **Untere Sensor-Leiste:** Zeigt für beide Melder den Bewegungsstatus (blauer Punkt) sowie den aktuellen Lux-Wert an.

---

### 7. PHP-Befehlsreferenz

#### `AL_TimerExpired(int $InstanceID): void`
Wird intern vom Timer `LightOffTimer` aufgerufen, stoppt den Timer und schaltet die Lampe aus, sofern sie eingeschaltet ist.

#### `RequestAction` (Aktionen für Visualisierung & Skripte)
```php
// Automatik aktivieren oder deaktivieren
RequestAction(IPS_GetObjectIDByIdent('AutoEnabled', $InstanceID), true);
```
Darüber hinaus unterstützt die HTML-Kachel intern die Aktionen `ToggleLight` und `ToggleAuto`.