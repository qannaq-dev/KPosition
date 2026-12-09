package dk.qannaq.kposition;

import android.Manifest;
import android.content.Context;
import android.content.Intent;
import android.location.Location;
import android.net.Uri;
import android.os.Build;
import android.provider.Settings;
import androidx.core.content.ContextCompat;
import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.PermissionState;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;
import java.util.List;

/** JavaScript bridge to the native TrackingService: start, stop, read the track. */
@CapacitorPlugin(
        name = "Tracker",
        permissions = {
                @Permission(alias = "location", strings = {
                        Manifest.permission.ACCESS_FINE_LOCATION,
                        Manifest.permission.ACCESS_COARSE_LOCATION }),
                @Permission(alias = "notifications", strings = {
                        Manifest.permission.POST_NOTIFICATIONS })
        })
public class TrackerPlugin extends Plugin {

    @PluginMethod
    public void start(PluginCall call) {
        if (getPermissionState("location") != PermissionState.GRANTED) {
            requestPermissionForAlias("location", call, "locationPermCallback");
            return;
        }
        if (Build.VERSION.SDK_INT >= 33 && getPermissionState("notifications") != PermissionState.GRANTED) {
            requestPermissionForAlias("notifications", call, "notificationPermCallback");
            return;
        }
        startService(call);
    }

    @PermissionCallback
    private void locationPermCallback(PluginCall call) {
        if (getPermissionState("location") == PermissionState.GRANTED) {
            start(call);
        } else {
            call.reject("Location permission denied", "NOT_AUTHORIZED");
        }
    }

    @PermissionCallback
    private void notificationPermCallback(PluginCall call) {
        // Start anyway - without it the notification is just hidden
        startService(call);
    }

    private void startService(PluginCall call) {
        Context ctx = getContext();
        TrackStore.setWanted(ctx, true);
        ContextCompat.startForegroundService(ctx, new Intent(ctx, TrackingService.class));
        JSObject r = status();
        r.put("running", true);
        call.resolve(r);
    }

    @PluginMethod
    public void stop(PluginCall call) {
        Context ctx = getContext();
        TrackStore.setWanted(ctx, false);
        ctx.stopService(new Intent(ctx, TrackingService.class));
        JSObject r = status();
        r.put("running", false);
        call.resolve(r);
    }

    /** Change mode ("precise"/"economy") and/or autoPause (true/false); applies at once if running. */
    @PluginMethod
    public void setOptions(PluginCall call) {
        Context ctx = getContext();
        String mode = call.getString("mode");
        Boolean autoPause = call.getBoolean("autoPause");
        if (mode != null) TrackStore.setMode(ctx, mode);
        if (autoPause != null) TrackStore.setAutoPause(ctx, autoPause);
        if (TrackingService.running) {
            Intent i = new Intent(ctx, TrackingService.class);
            i.setAction(TrackingService.ACTION_RECONFIGURE);
            ContextCompat.startForegroundService(ctx, i);
        }
        call.resolve(status());
    }

    @PluginMethod
    public void getStatus(PluginCall call) {
        call.resolve(status());
    }

    @PluginMethod
    public void getPoints(PluginCall call) {
        int since = call.getInt("since", 0);
        List<String[]> rows = TrackStore.read(getContext(), since);
        JSArray arr = new JSArray();
        for (String[] f : rows) {
            if (f.length < 6) continue;
            try {
                JSObject p = new JSObject();
                p.put("t", Long.parseLong(f[0]));
                p.put("lat", Double.parseDouble(f[1]));
                p.put("lng", Double.parseDouble(f[2]));
                p.put("acc", Integer.parseInt(f[3]));
                p.put("alt", f[4].isEmpty() ? null : Double.parseDouble(f[4]));
                p.put("spd", f[5].isEmpty() ? null : Double.parseDouble(f[5]));
                arr.put(p);
            } catch (NumberFormatException ignored) {}
        }
        JSObject r = new JSObject();
        r.put("points", arr);
        r.put("since", since);
        call.resolve(r);
    }

    @PluginMethod
    public void clear(PluginCall call) {
        TrackStore.clear(getContext());
        call.resolve(status());
    }

    /** Writes the track to a CSV file and opens the Android share menu. */
    @PluginMethod
    public void exportCsv(PluginCall call) {
        Context ctx = getContext();
        if (TrackStore.count(ctx) == 0) { call.reject("No points to export", "EMPTY"); return; }
        try {
            java.io.File f = TrackStore.exportCsv(ctx);
            Uri uri = androidx.core.content.FileProvider.getUriForFile(ctx,
                    ctx.getPackageName() + ".fileprovider", f);
            Intent send = new Intent(Intent.ACTION_SEND);
            send.setType("text/csv");
            send.putExtra(Intent.EXTRA_STREAM, uri);
            send.putExtra(Intent.EXTRA_SUBJECT, "KPosition track " + f.getName());
            send.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            Intent chooser = Intent.createChooser(send, "Export track");
            chooser.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            ctx.startActivity(chooser);
            JSObject r = new JSObject();
            r.put("file", f.getName());
            r.put("bytes", f.length());
            call.resolve(r);
        } catch (Exception e) {
            call.reject("Export failed: " + e.getMessage());
        }
    }

    /** Opens this app's settings page (battery: set to Unrestricted). */
    @PluginMethod
    public void openAppSettings(PluginCall call) {
        Intent i = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                Uri.fromParts("package", getContext().getPackageName(), null));
        i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
        getContext().startActivity(i);
        call.resolve();
    }

    private JSObject status() {
        Context ctx = getContext();
        JSObject r = new JSObject();
        r.put("running", TrackingService.running);
        r.put("gpsOff", TrackingService.gpsOff);
        r.put("paused", TrackingService.paused);
        r.put("provider", TrackingService.provider);
        r.put("mode", TrackStore.mode(ctx));
        r.put("autoPause", TrackStore.autoPause(ctx));
        r.put("count", TrackStore.count(ctx));
        r.put("total", TrackStore.total(ctx));
        Location l = TrackStore.lastFix;
        if (l != null) {
            JSObject f = new JSObject();
            f.put("lat", l.getLatitude());
            f.put("lng", l.getLongitude());
            f.put("acc", l.hasAccuracy() ? l.getAccuracy() : null);
            f.put("alt", l.hasAltitude() ? l.getAltitude() : null);
            f.put("spd", l.hasSpeed() ? l.getSpeed() : null);
            f.put("hdg", l.hasBearing() ? l.getBearing() : null);
            f.put("t", l.getTime());
            r.put("fix", f);
        }
        return r;
    }
}
