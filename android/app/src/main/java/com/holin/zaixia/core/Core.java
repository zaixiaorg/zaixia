package com.holin.zaixia.core;

import android.content.Context;
import android.net.Uri;
import android.util.Log;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;

/**
 * 内核桥：负责把 libzaixia-core.so 拉起来，并提供一薄层 REST 客户端。
 *
 * 这里刻意不引 Retrofit/OkHttp。整个 App 对内核只有 6 个调用，
 * 用 HttpURLConnection 手写反而少 1.5 MB 依赖，冷启动也更快。
 *
 * 作者：Holin
 */
public final class Core {

    private static final String TAG = "ZaixiaCore";
    public static final int PORT = 38931;

    private static final Core INSTANCE = new Core();

    public static Core get() {
        return INSTANCE;
    }

    private Process proc;
    private volatile boolean ready = false;

    private Core() {
    }

    public boolean isReady() {
        return ready;
    }

    public String base() {
        return "http://127.0.0.1:" + PORT;
    }

    /**
     * 确保内核在跑。阻塞，只能在子线程调用。
     * 已就绪直接返回；端口已被占用（比如服务被系统重启后残留）则直接复用。
     */
    public synchronized boolean ensure(Context ctx) {
        if (ready && proc != null && proc.isAlive()) {
            return true;
        }
        if (probe()) {
            ready = true;
            Log.i(TAG, "复用已在运行的内核");
            return true;
        }
        try {
            startProcess(ctx);
        } catch (Throwable t) {
            Log.e(TAG, "内核启动失败", t);
            return false;
        }
        // 冷启动到监听端口，实测 1~4 秒；给到 60 秒是照顾低端机首次解压
        for (int i = 0; i < 120; i++) {
            if (probe()) {
                ready = true;
                Log.i(TAG, "内核就绪，用时约 " + (i * 500) + "ms");
                return true;
            }
            try {
                Thread.sleep(500);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                return false;
            }
        }
        Log.e(TAG, "内核 60 秒未就绪");
        return false;
    }

    private void startProcess(Context ctx) throws Exception {
        File bin = resolveBinary(ctx);

        File storage = new File(ctx.getFilesDir(), "storage");
        if (!storage.exists() && !storage.mkdirs()) {
            throw new RuntimeException("无法创建数据目录");
        }
        File dl = ctx.getExternalFilesDir(null);
        if (dl == null) {
            dl = new File(ctx.getFilesDir(), "Downloads");
        }
        File downloads = new File(dl, "Downloads");
        if (!downloads.exists()) {
            downloads.mkdirs();
        }

        ProcessBuilder pb = new ProcessBuilder(
                bin.getAbsolutePath(),
                "-addr", "127.0.0.1",
                "-port", String.valueOf(PORT),
                "-storage", storage.getAbsolutePath(),
                "-download-dir", downloads.getAbsolutePath()
        );
        // 内核链接了 libc++_shared.so（BT 的 uTP 是 C++ 实现）。
        // link64 默认只在 /system/lib64 等系统目录找依赖，不会主动去 app 的
        // nativeLibraryDir；不显式给路径就是 CANNOT LINK EXECUTABLE。
        String libDir = bin.getParent();
        if (libDir != null) {
            String old = pb.environment().get("LD_LIBRARY_PATH");
            pb.environment().put("LD_LIBRARY_PATH",
                    old == null || old.isEmpty() ? libDir : libDir + ":" + old);
        }
        pb.redirectErrorStream(true);
        proc = pb.start();

        final Process p = proc;
        Thread t = new Thread(() -> {
            try (InputStream in = p.getInputStream()) {
                byte[] buf = new byte[4096];
                int n;
                while ((n = in.read(buf)) > 0) {
                    Log.i(TAG, new String(buf, 0, n, StandardCharsets.UTF_8).trim());
                }
            } catch (Exception ignored) {
            }
        }, "zaixia-core-log");
        t.setDaemon(true);
        t.start();
    }

    /**
     * 定位可执行内核。
     *
     * 正常情况就是 nativeLibraryDir 里那份——extractNativeLibs 在安装时解压并赋 755。
     * 但部分定制 ROM、刷机包、以及从某些渠道安装的包会丢执行位，直接 ProcessBuilder
     * 会抛 EACCES。所以退一步：复制到私有目录自己赋权，宁可多占 54 MB 也不能起不来。
     */
    private File resolveBinary(Context ctx) throws Exception {
        File installed = new File(ctx.getApplicationInfo().nativeLibraryDir, "libzaixia-core.so");
        if (!installed.exists()) {
            throw new RuntimeException("缺少内核文件：" + installed.getAbsolutePath());
        }
        if (installed.canExecute()) {
            return installed;
        }

        Log.w(TAG, "内核丢失执行位，复制到私有目录重赋权");
        File dir = new File(ctx.getFilesDir(), "bin");
        if (!dir.exists() && !dir.mkdirs()) {
            throw new RuntimeException("无法创建私有目录");
        }
        File copy = new File(dir, "zaixia-core");
        if (!copy.exists() || copy.length() != installed.length()) {
            copyFile(installed, copy);
        }
        copy.setExecutable(true, true);
        if (!copy.canExecute()) {
            try {
                Runtime.getRuntime()
                        .exec(new String[]{"chmod", "755", copy.getAbsolutePath()})
                        .waitFor();
            } catch (Exception ignored) {
                // 系统不给 chmod 就只能靠上一步的 setExecutable
            }
        }
        if (!copy.canExecute()) {
            throw new RuntimeException("内核不可执行：" + copy.getAbsolutePath());
        }
        return copy;
    }

    private static void copyFile(File from, File to) throws Exception {
        try (InputStream in = new java.io.FileInputStream(from);
             OutputStream out = new java.io.FileOutputStream(to)) {
            byte[] buf = new byte[1 << 16];
            int n;
            while ((n = in.read(buf)) > 0) {
                out.write(buf, 0, n);
            }
        }
    }

    private boolean probe() {
        HttpURLConnection c = null;
        try {
            c = (HttpURLConnection) new URL(base() + "/api/v1/info").openConnection();
            c.setConnectTimeout(700);
            c.setReadTimeout(1200);
            c.setRequestMethod("GET");
            return c.getResponseCode() == 200;
        } catch (Exception e) {
            return false;
        } finally {
            if (c != null) c.disconnect();
        }
    }

    public void shutdown() {
        ready = false;
        if (proc != null) {
            proc.destroy();
            proc = null;
        }
    }

    // ------------------------------------------------------------------ REST

    private JSONObject call(String method, String path, JSONObject body) throws Exception {
        HttpURLConnection c = (HttpURLConnection) new URL(base() + path).openConnection();
        try {
            c.setConnectTimeout(2500);
            c.setReadTimeout(20000);
            c.setRequestMethod(method);
            c.setRequestProperty("Accept", "application/json");
            if (body != null) {
                c.setDoOutput(true);
                c.setRequestProperty("Content-Type", "application/json; charset=utf-8");
                try (OutputStream os = c.getOutputStream()) {
                    os.write(body.toString().getBytes(StandardCharsets.UTF_8));
                }
            }
            int status = c.getResponseCode();
            InputStream in = status >= 400 ? c.getErrorStream() : c.getInputStream();
            String text = readAll(in);
            if (text.isEmpty()) {
                throw new RuntimeException("内核无响应（HTTP " + status + "）");
            }
            JSONObject o = new JSONObject(text);
            if (o.optInt("code", -1) != 0) {
                throw new RuntimeException(o.optString("msg", "内核返回错误"));
            }
            return o;
        } finally {
            c.disconnect();
        }
    }

    private static String readAll(InputStream in) throws Exception {
        if (in == null) return "";
        try (InputStream src = in; ByteArrayOutputStream bos = new ByteArrayOutputStream()) {
            byte[] buf = new byte[8192];
            int n;
            while ((n = src.read(buf)) > 0) bos.write(buf, 0, n);
            return bos.toString("UTF-8");
        }
    }

    /** 网络档位：返回内核探测结果与当前生效档位 */
    public JSONObject netProfile() throws Exception {
        return call("GET", "/api/app/netprofile", null).optJSONObject("data");
    }

    /** 锁定网络档位：auto / conservative / standard / aggressive */
    public JSONObject setNetMode(String mode) throws Exception {
        JSONObject body = new JSONObject();
        body.put("mode", mode);
        return call("POST", "/api/app/netprofile", body).optJSONObject("data");
    }

    public List<TaskItem> tasks() throws Exception {
        JSONObject r = call("GET", "/api/v1/tasks", null);
        JSONArray arr = r.optJSONArray("data");
        List<TaskItem> out = new ArrayList<>();
        if (arr != null) {
            for (int i = 0; i < arr.length(); i++) {
                JSONObject o = arr.optJSONObject(i);
                if (o != null) out.add(TaskItem.from(o));
            }
        }
        return out;
    }

    /**
     * 各任务的节点数：{"taskId": {"total":N,"active":N,"seeders":N}}。
     * 内核那一侧有 5 秒缓存与 2.5 秒单任务超时，这边失败就当没有，不影响列表。
     */
    public JSONObject peers() throws Exception {
        JSONObject r = call("GET", "/api/app/peers", null);
        JSONObject d = r.optJSONObject("data");
        return d != null ? d : new JSONObject();
    }

    /**
     * 电驴网络体检：服务器表 / 节点表 / Kad / 端口，字段跟 PC 设置页那套一致。
     * 第一次拉 server.met 要几秒，所以调用放在子线程。
     */
    public JSONObject ed2kStatus() throws Exception {
        JSONObject r = call("GET", "/api/app/ed2k/servers", null);
        JSONObject d = r.optJSONObject("data");
        return d != null ? d : new JSONObject();
    }

    public String addTask(String url) throws Exception {
        JSONObject req = new JSONObject();
        req.put("url", url);
        JSONObject body = new JSONObject();
        body.put("req", req);
        body.put("opts", new JSONObject());
        JSONObject r = call("POST", "/api/v1/tasks", body);
        return r.optString("data", "");
    }

    public void pause(String id) throws Exception {
        call("PUT", "/api/v1/tasks/" + id + "/pause", new JSONObject());
    }

    public void resume(String id) throws Exception {
        call("PUT", "/api/v1/tasks/" + id + "/continue", new JSONObject());
    }

    public void delete(String id) throws Exception {
        call("DELETE", "/api/v1/tasks/" + id + "?force=true", null);
    }

    public void pauseAll() throws Exception {
        call("POST", "/api/app/tasks/pause-all", new JSONObject());
    }

    public void resumeAll() throws Exception {
        call("POST", "/api/app/tasks/resume-all", new JSONObject());
    }

    /** 播放地址：内核的流式端点，下载中的文件也支持 Range，拖进度条能用。 */
    public String playUrl(String taskId, String relPath) {
        StringBuilder sb = new StringBuilder(base())
                .append("/fs/tasks/").append(taskId).append('/');
        String[] segs = relPath.split("/");
        for (int i = 0; i < segs.length; i++) {
            if (i > 0) sb.append('/');
            sb.append(Uri.encode(segs[i]));
        }
        return sb.toString();
    }
}
