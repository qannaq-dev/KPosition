package dk.qannaq.kposition;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Intent;
import android.content.pm.ServiceInfo;
import android.location.Location;
import android.location.LocationListener;
import android.location.LocationManager;
import android.os.Build;
import android.os.Bundle;
import android.os.IBinder;
import android.os.Looper;
import androidx.core.app.NotificationCompat;
import java.util.Locale;

/**
 * Foreground service that records GPS positions on its own.
 * It keeps running when the app is swiped away; it stops only when
 * the app tells it to (Stop tracking).
 */
public class TrackingService extends Service implements LocationListener {
    private static final String CHANNEL = "tracking";
    private static final int NOTIFICATION_ID = 1;
    private static final long INTERVAL_MS = 2000;

    static volatile boolean running = false;
    static volatile boolean gpsOff = false;

    private LocationManager lm;
    private boolean listening = false;

    @Override
    public void onCreate() {
        super.onCreate();
        lm = (LocationManager) getSystemService(LOCATION_SERVICE);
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

        if (!listening) {
            try {
                lm.requestLocationUpdates(LocationManager.GPS_PROVIDER, INTERVAL_MS, 0f, this,
                        Looper.getMainLooper());
                listening = true;
                gpsOff = !lm.isProviderEnabled(LocationManager.GPS_PROVIDER);
            } catch (SecurityException e) {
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
        if (listening) {
            lm.removeUpdates(this);
            listening = false;
        }
        running = false;
        super.onDestroy();
    }

    @Override
    public IBinder onBind(Intent intent) { return null; }

    // ---- Location ----

    private int sinceNotify = 0;

    @Override
    public void onLocationChanged(Location location) {
        gpsOff = false;
        if (TrackStore.addFix(this, location) && ++sinceNotify >= 5) {
            sinceNotify = 0;
            updateNotification();
        }
    }

    @Override
    public void onProviderEnabled(String provider) { gpsOff = false; updateNotification(); }

    @Override
    public void onProviderDisabled(String provider) { gpsOff = true; updateNotification(); }

    @Override
    @SuppressWarnings("deprecation")
    public void onStatusChanged(String provider, int status, Bundle extras) {}

    // ---- Notification ----

    private Notification buildNotification() {
        Intent open = new Intent(this, MainActivity.class);
        open.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent pi = PendingIntent.getActivity(this, 0, open,
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);

        String text;
        if (gpsOff) {
            text = "GPS is turned off - turn on Location to record";
        } else {
            double km = TrackStore.total(this) / 1000.0;
            text = String.format(Locale.US, "%d points · %.2f km · open the app to stop",
                    TrackStore.count(this), km);
        }

        return new NotificationCompat.Builder(this, CHANNEL)
                .setSmallIcon(R.drawable.ic_stat_track)
                .setColor(0xFF4C8DFF)
                .setContentTitle("KPosition is tracking")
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
