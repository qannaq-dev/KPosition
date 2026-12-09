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
    // Filters per mode: ignore fixes worse than MAX_ACCURACY, and steps shorter than MIN_STEP
    private static final float PRECISE_MAX_ACCURACY = 50f, PRECISE_MIN_STEP = 3f;
    private static final float ECONOMY_MAX_ACCURACY = 150f, ECONOMY_MIN_STEP = 20f;

    static final String MODE_PRECISE = "precise";
    static final String MODE_ECONOMY = "economy";

    /** Latest fix from the GPS, saved or not (for the live marker). */
    static volatile Location lastFix = null;

    /** All saved lines, loaded from the file once and kept in memory. */
    private static List<String> lines = null;

    private static void ensureLoaded(Context c) {
        if (lines != null) return;
        lines = new ArrayList<>();
        File f = file(c);
        if (!f.exists()) return;
        try (BufferedReader r = new BufferedReader(new FileReader(f))) {
            String s;
            while ((s = r.readLine()) != null) if (!s.isEmpty()) lines.add(s);
        } catch (IOException ignored) {}
    }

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
        boolean eco = MODE_ECONOMY.equals(mode(c));
        float maxAcc = eco ? ECONOMY_MAX_ACCURACY : PRECISE_MAX_ACCURACY;
        float minStep = eco ? ECONOMY_MIN_STEP : PRECISE_MIN_STEP;
        float acc = l.hasAccuracy() ? l.getAccuracy() : 999f;
        if (acc > maxAcc) return false;

        SharedPreferences p = prefs(c);
        double total = Double.longBitsToDouble(p.getLong("total", 0L));
        if (p.contains("lastLat")) {
            double lat0 = Double.longBitsToDouble(p.getLong("lastLat", 0L));
            double lng0 = Double.longBitsToDouble(p.getLong("lastLng", 0L));
            float[] d = new float[1];
            Location.distanceBetween(lat0, lng0, l.getLatitude(), l.getLongitude(), d);
            if (d[0] < Math.max(minStep, acc / 2f)) return false;
            total += d[0];
        }

        String line = String.format(Locale.US, "%d,%.6f,%.6f,%d,%s,%s\n",
                l.getTime(), l.getLatitude(), l.getLongitude(), Math.round(acc),
                l.hasAltitude() ? String.valueOf(Math.round(l.getAltitude())) : "",
                l.hasSpeed() ? String.format(Locale.US, "%.2f", l.getSpeed()) : "");
        ensureLoaded(c);
        try (FileWriter w = new FileWriter(file(c), true)) {
            w.write(line);
        } catch (IOException e) {
            return false;
        }
        lines.add(line.trim());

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
        ensureLoaded(c);
        List<String[]> out = new ArrayList<>();
        for (int i = Math.max(0, since); i < lines.size(); i++) out.add(lines.get(i).split(",", -1));
        return out;
    }

    /** Writes the whole track as a CSV file with a header, for sharing. */
    static synchronized File exportCsv(Context c) throws IOException {
        ensureLoaded(c);
        java.text.SimpleDateFormat iso = new java.text.SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", Locale.US);
        java.text.SimpleDateFormat stamp = new java.text.SimpleDateFormat("yyyyMMdd-HHmm", Locale.US);
        File dir = new File(c.getCacheDir(), "export");
        //noinspection ResultOfMethodCallIgnored
        dir.mkdirs();
        File[] old = dir.listFiles();
        if (old != null) for (File o : old) //noinspection ResultOfMethodCallIgnored
            o.delete();
        File out = new File(dir, "kposition-" + stamp.format(new java.util.Date()) + ".csv");
        try (FileWriter w = new FileWriter(out)) {
            w.write("time,time_ms,lat,lng,accuracy_m,altitude_m,speed_ms\n");
            for (String line : lines) {
                String[] f = line.split(",", -1);
                String t = "";
                try { t = iso.format(new java.util.Date(Long.parseLong(f[0]))); } catch (NumberFormatException ignored) {}
                w.write(t + "," + line + "\n");
            }
        }
        return out;
    }

    static synchronized int count(Context c) { return prefs(c).getInt("count", 0); }

    static synchronized double total(Context c) {
        return Double.longBitsToDouble(prefs(c).getLong("total", 0L));
    }

    static synchronized void clear(Context c) {
        //noinspection ResultOfMethodCallIgnored
        file(c).delete();
        lines = new ArrayList<>();
        prefs(c).edit().remove("lastLat").remove("lastLng").remove("total").remove("count").apply();
    }

    /** Whether the user wants tracking on (survives process restarts). */
    static boolean isWanted(Context c) { return prefs(c).getBoolean("wanted", false); }

    static void setWanted(Context c, boolean on) { prefs(c).edit().putBoolean("wanted", on).apply(); }

    /** "precise" (GPS every 2 s) or "economy" (Wi-Fi/cell towers every 30 s). */
    static String mode(Context c) { return prefs(c).getString("mode", MODE_PRECISE); }

    static void setMode(Context c, String mode) {
        prefs(c).edit().putString("mode", MODE_ECONOMY.equals(mode) ? MODE_ECONOMY : MODE_PRECISE).apply();
    }

    /** Turn location off while standing still, back on when moving. */
    static boolean autoPause(Context c) { return prefs(c).getBoolean("autoPause", true); }

    static void setAutoPause(Context c, boolean on) { prefs(c).edit().putBoolean("autoPause", on).apply(); }
}
