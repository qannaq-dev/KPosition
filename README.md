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

Roadmap: background tracking service with start/stop notification → GPX export → optional upload.
