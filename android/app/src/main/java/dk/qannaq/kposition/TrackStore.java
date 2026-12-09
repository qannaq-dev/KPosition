package dk.qannaq.kposition;

import android.content.Context;
import android.content.SharedPreferences;
import android.location.Location;
import java.io.BufferedReader;
import java.io.File;
import java.io.FileReader;
import java.io.FileWriter;
import java.io.IOException;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

/**
 * Stores the recorded track in a CSV file in the app's private storage.
 * Used by the background service (writes) and the plugin (reads), so it
 * works whether or not the app's window is open.
 *
 * Line format: time_ms,lat,lng,accuracy_m,altitude_m,speed_ms
 */
final class TrackStore {
    private static final String FILE = "track.csv";
    private static final String PREFS = "kposition";
    private static final float MAX_ACCURACY = 50f;   // ignore fixes worse than this
    private static final float MIN_STEP = 3f;        // minimum metres between saved points

    /** Latest fix from the GPS, saved or not (for the live marker). */
    static volatile Location lastFix = null;

    private TrackStore() {}

    private static SharedPreferences prefs(Context c) {
        return c.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    private static File file(Context c) {
        return new File(c.getFilesDir(), FILE);
    }

    /** Returns true if the fix was saved as a new track point. */
    static synchronized boolean addFix(Context c, Location l) {
        lastFix = l;
        float acc = l.hasAccuracy() ? l.getAccuracy() : 999f;
        if (acc > MAX_ACCURACY) return false;

        SharedPreferences p = prefs(c);
        double total = Double.longBitsToDouble(p.getLong("total", 0L));
        if (p.contains("lastLat")) {
            double lat0 = Double.longBitsToDouble(p.getLong("lastLat", 0L));
            double lng0 = Double.longBitsToDouble(p.getLong("lastLng", 0L));
            float[] d = new float[1];
            Location.distanceBetween(lat0, lng0, l.getLatitude(), l.getLongitude(), d);
            if (d[0] < Math.max(MIN_STEP, acc / 2f)) return false;
            total += d[0];
        }

        String line = String.format(Locale.US, "%d,%.6f,%.6f,%d,%s,%s\n",
                l.getTime(), l.getLatitude(), l.getLongitude(), Math.round(acc),
                l.hasAltitude() ? String.valueOf(Math.round(l.getAltitude())) : "",
                l.hasSpeed() ? String.format(Locale.US, "%.2f", l.getSpeed()) : "");
        try (FileWriter w = new FileWriter(file(c), true)) {
            w.write(line);
        } catch (IOException e) {
            return false;
        }

        p.edit()
                .putLong("lastLat", Double.doubleToRawLongBits(l.getLatitude()))
                .putLong("lastLng", Double.doubleToRawLongBits(l.getLongitude()))
                .putLong("total", Double.doubleToRawLongBits(total))
                .putInt("count", p.getInt("count", 0) + 1)
                .apply();
        return true;
    }

    /** Points from index `since` onwards, each as the split CSV fields. */
    static synchronized List<String[]> read(Context c, int since) {
        List<String[]> out = new ArrayList<>();
        File f = file(c);
        if (!f.exists()) return out;
        try (BufferedReader r = new BufferedReader(new FileReader(f))) {
            String s;
            int i = 0;
            while ((s = r.readLine()) != null) {
                if (s.isEmpty()) continue;
                if (i++ >= since) out.add(s.split(",", -1));
            }
        } catch (IOException ignored) {}
        return out;
    }

    static synchronized int count(Context c) { return prefs(c).getInt("count", 0); }

    static synchronized double total(Context c) {
        return Double.longBitsToDouble(prefs(c).getLong("total", 0L));
    }

    static synchronized void clear(Context c) {
        //noinspection ResultOfMethodCallIgnored
        file(c).delete();
        prefs(c).edit().remove("lastLat").remove("lastLng").remove("total").remove("count").apply();
    }

    /** Whether the user wants tracking on (survives process restarts). */
    static boolean isWanted(Context c) { return prefs(c).getBoolean("wanted", false); }

    static void setWanted(Context c, boolean on) { prefs(c).edit().putBoolean("wanted", on).apply(); }
}
