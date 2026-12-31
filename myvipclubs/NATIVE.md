# Phone app: Capacitor, Pushwoosh and geofencing

The Ionic app is wrapped with **Capacitor 8** (Pushwoosh's plugin does not support
Capacitor 9 on iOS yet). Android lives in `android/`. iOS has not been added.

## How an arrival works

1. Member turns on **Profile > Arrival alerts** and allows location "all the time".
2. The phone watches a geofence around each venue the member is on the list for
   (closest 20). `src/app/native/arrival-alerts.service.ts`
3. Crossing one makes native code `POST /api/arrivals`, even with the app closed.
   It uses a token that can only report arrivals.
4. The server checks approval, venue access, opt-in, age of the report, and whether
   the team was already told. `api/src/routes/Arrivals.php`
5. It looks up the venue's owners, managers and approved staff and pushes to them by
   account id. `api/src/Pushwoosh.php`. If the push fails and Twilio is set up, it texts.
6. Tapping the push opens `/arrival/:id`. Preferences appear only if the member
   agreed to share them and left "do not share" empty.

"I'm here" uses the same endpoint, as a backup for members who decline location.

## Turning push on

| What | Where it goes | Secret? |
| --- | --- | --- |
| Pushwoosh Application Code | `src/environments/environment.ts` and `api/config.php` | No |
| Pushwoosh **server** API token | `api/config.php` only | **Yes** |
| Firebase `google-services.json` (package `com.myvipclubs.app`) | `android/app/` | No |
| Firebase service account JSON | Uploaded in the Pushwoosh control panel | **Yes** |

Then run `api/migrations/2026-12-31_arrivals.sql` once, upload the API, and use
**Admin > Venues > Send test alert** before testing any walking.

## Build

```bash
npm ci
npm run android:apk   # android/app/build/outputs/apk/debug/app-debug.apk
```

Needs JDK 21 and the Android SDK (platform 36). `android/app/debug.keystore` is a shared
test key. The Play Store needs its own private key, and Google reviews any app that
asks for background location.
