package com.holin.zaixia.core;

import android.content.Context;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.util.Log;

import org.json.JSONObject;

import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * 链路类型上报（作者 Holin）
 *
 * 为什么有这个东西：安卓 app 进程读 net.Interfaces() 会被 SELinux 拦掉，
 * 内核自己永远判出 unknown，等于网络档位在手机上是瞎的。
 * 这里用 ConnectivityManager 判准（wifi / 移动网 / 有线），回传给内核定档。
 * 只报类型，不报运营商、不报 SSID、不报 MAC。
 */
public final class NetInfo {

    private static final String TAG = "ZaixiaNet";
    private static final ExecutorService IO = Executors.newSingleThreadExecutor();
    private static boolean watching = false;

    private NetInfo() {
    }

    /** 当前链路类型；判不出来返回空串，内核那边就退回自己的接口名判断 */
    public static String kindOf(Context ctx) {
        ConnectivityManager cm =
                (ConnectivityManager) ctx.getSystemService(Context.CONNECTIVITY_SERVICE);
        if (cm == null) return "";
        Network n = cm.getActiveNetwork();
        if (n == null) return "";
        NetworkCapabilities c = cm.getNetworkCapabilities(n);
        if (c == null) return "";
        if (c.hasTransport(NetworkCapabilities.TRANSPORT_WIFI)) return "wifi";
        if (c.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)) return "cellular";
        if (c.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET)) return "ethernet";
        return "";
    }

    /** 把当前链路类型告诉内核。内核还没起来就安静失败，等网络变化或下次进页面再推 */
    public static void push(Context ctx) {
        final Context app = ctx.getApplicationContext();
        final String kind = kindOf(app);
        if (kind.isEmpty()) return;
        IO.execute(() -> {
            HttpURLConnection c = null;
            try {
                c = (HttpURLConnection) new URL(Core.get().base() + "/api/app/netprofile").openConnection();
                c.setConnectTimeout(1500);
                c.setReadTimeout(4000);
                c.setRequestMethod("POST");
                c.setRequestProperty("Content-Type", "application/json; charset=utf-8");
                c.setDoOutput(true);
                JSONObject body = new JSONObject();
                body.put("link", kind);
                try (OutputStream os = c.getOutputStream()) {
                    os.write(body.toString().getBytes(StandardCharsets.UTF_8));
                }
                c.getResponseCode();
            } catch (Exception e) {
                Log.d(TAG, "上报链路失败: " + e.getMessage());
            } finally {
                if (c != null) c.disconnect();
            }
        });
    }

    /** 网络一换就重推，免得从 Wi-Fi 切到 4G 后档位还停在旧值 */
    public static synchronized void watch(Context ctx) {
        if (watching) return;
        watching = true;
        final Context app = ctx.getApplicationContext();
        ConnectivityManager cm = (ConnectivityManager) app.getSystemService(Context.CONNECTIVITY_SERVICE);
        if (cm == null) return;
        try {
            cm.registerDefaultNetworkCallback(new ConnectivityManager.NetworkCallback() {
                @Override
                public void onAvailable(Network network) {
                    push(app);
                }

                @Override
                public void onCapabilitiesChanged(Network network, NetworkCapabilities caps) {
                    push(app);
                }
            });
        } catch (Exception e) {
            Log.d(TAG, "注册网络回调失败: " + e.getMessage());
        }
    }
}
