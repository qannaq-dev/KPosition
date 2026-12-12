# KPosition

Live GPS position on a map. Uses Leaflet with OpenStreetMap (streets) and Esri (satellite) tiles, so no API key is needed.

- Blue dot with accuracy circle
- Follow mode (turns off when you drag the map)
- Track line and distance travelled
- "Open in Google Maps" button

Open over HTTPS (GitHub Pages), tap **Start GPS**, and allow location access.

## Android app

The same page is wrapped as an Android app with [Capacitor](https://capacitorjs.com).

- Every push to `main` builds an APK with GitHub Actions.
- Download it from the **latest** release: Releases → *KPosition (latest build)* → `KPosition.apk`.
- New builds are signed with the same (experiment-only) key in `android/kposition-debug.keystore`, so they install as updates.

Local build: `npm ci && npm run sync`, then open `android/` in Android Studio.

### Background tracking (app only)

Tracking runs in a native Android foreground service (`TrackingService.java`), not in the web page:

- **Start tracking** starts the service; a permanent notification shows points and distance.
- It keeps recording when the app is in the background **or swiped away** from recent apps.
- It stops only when you tap **Stop tracking** in the app.
- Points are saved by the service to `track.csv` in the app's private storage; the page reads them through the small `Tracker` plugin (`TrackerPlugin.java`).
- **Mode**: *precise* (GPS, every 2 s) or *economy* (Wi-Fi/cell towers, every 30 s, ~20–150 m accuracy, much less battery).
- **Auto-pause**: after 3 min within ~30 m, location is turned off; the phone's significant-motion sensor turns it back on when you move (backup check every 5 min).
- **Battery settings** opens the app's settings page - set battery use to *Unrestricted* if your phone pauses it.

### Export

**Export CSV** shares the whole track as `kposition-YYYYMMDD-HHMM.csv`:

```
time,time_ms,lat,lng,accuracy_m,altitude_m,speed_ms
2026-12-09T13:32:00+01:00,1765283520000,55.676098,12.568337,8,23,1.42
```

In the app it opens the Android share menu; on the web it shares or downloads the file.

## Server viewer

`server/Pgm/kposition.php` shows the exported tracks on a map with a timeline. Put it in a `Pgm` folder on your web server, with the CSV files in a `PgmData` folder next to it:

```
Pgm/kposition.php
PgmData/kposition-20261209-1350.csv
PgmData/kposition-....csv
```

It reads every `kposition*` file (export format or raw app format), merges them and drops duplicates.

### Login (`server/Pgm/auth.php`)

Shared login for every page in `Pgm`. Put this as the first line of a page:

```php
require __DIR__ . '/auth.php';
```

First time: open any page, choose a password, and paste the generated `$AUTH_PASSWORD_HASH = '...';` line into `auth.php`. Sessions end after 12 h idle; 10 wrong passwords lock that IP for 15 min.

`server/PgmData/.htaccess` stops the data files being downloaded directly (Apache; on nginx use `location /PgmData/ { deny all; }`).

The viewer can hide two kinds of bad GPS data (display only - files are untouched):
- **Remove jumps**: single points that shoot out and straight back.
- **Remove phantom speed**: points claiming more than 15 km/h with accuracy worse than 15 m - the GPS chip "driving" the position around indoors.

Roadmap:
- Automatic periodic export → upload to the server.
- Use the motion sensor to hold the position when the phone is still (stops indoor drift, makes auto-pause work indoors).
- Google fused location instead of plain GPS.
