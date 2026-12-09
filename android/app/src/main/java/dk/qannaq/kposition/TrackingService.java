package dk.qannaq.kposition;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Intent;
import android.content.pm.ServiceInfo;
import android.hardware.Sensor;
import android.hardware.SensorManager;
import android.hardware.TriggerEvent;
import android.hardware.TriggerEventListener;
import android.location.Location;
import android.location.LocationListener;
import android.location.LocationManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import androidx.core.app.NotificationCompat;
import java.util.Locale;

/**
 * Foreground service that records positions on its own.
 * It keeps running when the app is swiped away; it stops only when
 * the app tells it to (Stop tracking).
 *
 * Modes:
 *   precise  - GPS, a fix every 2 s
 *   economy  - Wi-Fi / cell towers, a fix every 30 s (falls back to slow GPS)
 *
 * Auto-pause: if you stay within a small area for STILL_MS, location updates
 * are turned off. The phone's "significant motion" sensor (very low power)
 * wakes it up when you start moving; a slow check every 5 min is a backup.
 */
public class TrackingService extends Service implements LocationListener {
    static final String ACTION_RECONFIGURE = "dk.qannaq.kposition.RECONFIGURE";

    private static final String CHANNEL = "tracking";
    private static final int NOTIFICATION_ID = 1;

    private static final long PRECISE_INTERVAL_MS = 2_000;
    private static final long ECONOMY_INTERVAL_MS = 30_000;
    private static final long PAUSED_CHECK_MS = 5 * 60_000;   // backup check while paused
    private static final long STILL_MS = 3 * 60_000;          // still this long -> pause
    private static final float STILL_RADIUS_M = 30f;          // "still" = within this distance
    private static final float RESUME_DISTANCE_M = 100f;      // backup check: moved this far -> resume

    static volatile boolean running = false;
    static volatile boolean gpsOff = false;
    static volatile boolean paused = false;
    static volatile String provider = "";

    private LocationManager lm;
    private SensorManager sm;
    private Sensor sigMotion;
    private final Handler main = new Handler(Looper.getMainLooper());
    private boolean listening = false;
    private boolean triggerArmed = false;

    // Stillness detection
    private Location anchor = null;
    private long anchorTime = 0;

    private final TriggerEventListener motionTrigger = new TriggerEventListener() {
        @Override
        public void onTrigger(TriggerEvent event) {
            triggerArmed = false;            // one-shot sensor
            main.post(() -> { if (paused) resume(); });
        }
    };

    @Override
    public void onCreate() {
        super.onCreate();
        lm = (LocationManager) getSystemService(LOCATION_SERVICE);
        sm = (SensorManager) getSystemService(SENSOR_SERVICE);
        if (sm != null) sigMotion = sm.getDefaultSensor(Sensor.TYPE_SIGNIFICANT_MOTION);
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationChannel ch = new NotificationChannel(CHANNEL, "Background tracking",
                    NotificationManager.IMPORTANCE_LOW);
            ch.setDescription("Shown while KPosition records your position");
            ch.setShowBadge(false);
            getSystemService(NotificationManager.class).createNotificationChannel(ch);
        }
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        // Restarted by the system after being killed, but the user had stopped tracking
        if (intent == null && !TrackStore.isWanted(this)) {
            stopSelf();
            return START_NOT_STICKY;
        }

        try {
            if (Build.VERSION.SDK_INT >= 29) {
                startForeground(NOTIFICATION_ID, buildNotification(),
                        ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION);
            } else {
                startForeground(NOTIFICATION_ID, buildNotification());
            }
        } catch (Exception e) {
            // Not allowed to start (e.g. restarted from background without permission)
            TrackStore.setWanted(this, false);
            stopSelf();
            return START_NOT_STICKY;
        }

        boolean reconfigure = intent != null && ACTION_RECONFIGURE.equals(intent.getAction());
        if (reconfigure && paused && !TrackStore.autoPause(this)) {
            resume();                         // auto-pause switched off while paused
        } else if (!listening || reconfigure) {
            if (!paused) anchor = null;       // keep the pause point for the backup check
            if (!startUpdates()) {
                TrackStore.setWanted(this, false);
                stopSelf();
                return START_NOT_STICKY;
            }
        }
        running = true;
        updateNotification();
        // Ask Android to restart the service if it ever has to kill it
        return START_STICKY;
    }

    @Override
    public void onTaskRemoved(Intent rootIntent) {
        // App swiped away from recents: keep tracking.
        super.onTaskRemoved(rootIntent);
    }

    @Override
    public void onDestroy() {
        stopUpdates();
        disarmTrigger();
        running = false;
        paused = false;
        provider = "";
        super.onDestroy();
    }

    @Override
    public IBinder onBind(Intent intent) { return null; }

    // ---- Location updates ----

    private boolean hasNetworkProvider() {
        return lm.getAllProviders().contains(LocationManager.NETWORK_PROVIDER)
                && lm.isProviderEnabled(LocationManager.NETWORK_PROVIDER);
    }

    /** (Re)registers for location updates according to mode and pause state. */
    private boolean startUpdates() {
        stopUpdates();
        boolean eco = TrackStore.MODE_ECONOMY.equals(TrackStore.mode(this));
        String prov;
        long interval;
        if (eco && hasNetworkProvider()) {
            prov = LocationManager.NETWORK_PROVIDER;
            interval = paused ? PAUSED_CHECK_MS : ECONOMY_INTERVAL_MS;
        } else {
            prov = LocationManager.GPS_PROVIDER;
            interval = paused ? PAUSED_CHECK_MS : (eco ? ECONOMY_INTERVAL_MS : PRECISE_INTERVAL_MS);
        }
        try {
            lm.requestLocationUpdates(prov, interval, 0f, this, Looper.getMainLooper());
            listening = true;
            provider = prov;
            gpsOff = !lm.isProviderEnabled(prov);
            return true;
        } catch (SecurityException | IllegalArgumentException e) {
            return false;
        }
    }

    private void stopUpdates() {
        if (listening) {
            lm.removeUpdates(this);
            listening = false;
        }
    }

    private void pause() {
        paused = true;
        startUpdates();                      // slow backup check
        armTrigger();
        updateNotification();
    }

    private void resume() {
        paused = false;
        disarmTrigger();
        anchor = null;
        startUpdates();
        updateNotification();
    }

    private void armTrigger() {
        if (sigMotion != null && !triggerArmed) {
            triggerArmed = sm.requestTriggerSensor(motionTrigger, sigMotion);
        }
    }

    private void disarmTrigger() {
        if (sigMotion != null && triggerArmed) {
            sm.cancelTriggerSensor(motionTrigger, sigMotion);
            triggerArmed = false;
        }
    }

    private int sinceNotify = 0;

    @Override
    public void onLocationChanged(Location l) {
        gpsOff = false;
        float acc = l.hasAccuracy() ? l.getAccuracy() : 999f;

        if (paused) {
            // Backup check: resume if we have clearly moved
            TrackStore.lastFix = l;
            if (anchor != null && l.distanceTo(anchor) > Math.max(RESUME_DISTANCE_M, acc)) resume();
            return;
        }

        if (TrackStore.addFix(this, l) && ++sinceNotify >= 5) {
            sinceNotify = 0;
            updateNotification();
        }

        // Stillness detection
        if (!TrackStore.autoPause(this)) return;
        if (anchor == null || l.distanceTo(anchor) > Math.max(STILL_RADIUS_M, acc)) {
            anchor = l;
            anchorTime = System.currentTimeMillis();
        } else if (System.currentTimeMillis() - anchorTime > STILL_MS) {
            pause();
        }
    }

    @Override
    public void onProviderEnabled(String p) { gpsOff = false; updateNotification(); }

    @Override
    public void onProviderDisabled(String p) { gpsOff = true; updateNotification(); }

    @Override
    @SuppressWarnings("deprecation")
    public void onStatusChanged(String p, int status, Bundle extras) {}

    // ---- Notification ----

    private Notification buildNotification() {
        Intent open = new Intent(this, MainActivity.class);
        open.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent pi = PendingIntent.getActivity(this, 0, open,
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);

        boolean eco = TrackStore.MODE_ECONOMY.equals(TrackStore.mode(this));
        String title = paused ? "KPosition - paused (not moving)"
                : "KPosition is tracking" + (eco ? " (economy)" : "");
        String text;
        if (gpsOff) {
            text = "Location is turned off - turn it on to record";
        } else {
            text = String.format(Locale.US, "%d points · %.2f km · %s",
                    TrackStore.count(this), TrackStore.total(this) / 1000.0,
                    paused ? "resumes when you move" : "open the app to stop");
        }

        return new NotificationCompat.Builder(this, CHANNEL)
                .setSmallIcon(R.drawable.ic_stat_track)
                .setColor(0xFF4C8DFF)
                .setContentTitle(title)
                .setContentText(text)
                .setContentIntent(pi)
                .setOngoing(true)
                .setOnlyAlertOnce(true)
                .setCategory(NotificationCompat.CATEGORY_SERVICE)
                .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
                .build();
    }

    private void updateNotification() {
        NotificationManager nm = getSystemService(NotificationManager.class);
        if (nm != null) nm.notify(NOTIFICATION_ID, buildNotification());
    }
}
