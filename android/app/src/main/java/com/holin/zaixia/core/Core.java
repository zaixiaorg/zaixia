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

    /** 内核最近 40 行输出（stdout+stderr 合并），起不来时用来定位，别再让用户干等。 */
    private final java.util.ArrayDeque<String> tail = new java.util.ArrayDeque<>();
    /** 最近一次启动失败的原因，界面直接展示。 */
    private volatile String lastError = null;

    private Core() {
    }

    public boolean isReady() {
        return ready;
    }

    /** 最近一次启动失败的原因；成功时为 null。 */
    public String lastError() {
        return lastError;
    }

    /** 内核输出尾部，用于"诊断信息"展示。 */
    public String tailText() {
        synchronized (tail) {
            StringBuilder sb = new StringBuilder();
            for (String s : tail) sb.append(s).append('\n');
            return sb.toString().trim();
        }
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
            fail("启动失败：" + brief(t));
            return false;
        }
        // 冷启动到监听端口，实测 1~4 秒；给到 60 秒是照顾低端机首次解压
        for (int i = 0; i < 120; i++) {
            if (probe()) {
                ready = true;
                lastError = null;
                Log.i(TAG, "内核就绪，用时约 " + (i * 500) + "ms");
                return true;
            }
            // 进程已经退出就别再空转 60 秒了，直接把退出码和 stderr 抛给界面
            if (proc != null && !proc.isAlive() && i > 2) {
                fail("内核进程已退出（exit=" + exitCode() + "）" + tailBrief());
                return false;
            }
            try {
                Thread.sleep(500);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                fail("启动被中断");
                return false;
            }
        }
        Log.e(TAG, "内核 60 秒未就绪");
        fail("内核 60 秒未监听端口" + tailBrief());
        return false;
    }

    private int exitCode() {
        try {
            return proc == null ? -1 : proc.exitValue();
        } catch (Exception e) {
            return -1;
        }
    }

    private String tailBrief() {
        String t = tailText();
        if (t.isEmpty()) return "";
        String[] lines = t.split("\n");
        StringBuilder sb = new StringBuilder("；输出：");
        int from = Math.max(0, lines.length - 3);
        for (int i = from; i < lines.length; i++) {
            if (i > from) sb.append(" | ");
            String s = lines[i].trim();
            if (s.length() > 120) s = s.substring(0, 120) + "…";
            sb.append(s);
        }
        return sb.toString();
    }

    private void fail(String why) {
        lastError = why;
        Log.e(TAG, why);
    }

    private static String brief(Throwable t) {
        String m = t.getMessage();
        if (m == null || m.isEmpty()) m = t.getClass().getSimpleName();
        return m.length() > 160 ? m.substring(0, 160) + "…" : m;
    }

    private void startProcess(Context ctx) throws Exception {
        File bin = resolveBinary(ctx);
        assertExecutable(bin);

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

        final File logFile = new File(ctx.getFilesDir(), "core-boot.log");
        final Process p = proc;
        Thread t = new Thread(() -> {
            OutputStream fileOut = null;
            try {
                if (logFile.length() > 256 * 1024) {
                    //noinspection ResultOfMethodCallIgnored
                    logFile.delete();
                }
                fileOut = new java.io.FileOutputStream(logFile, true);
                fileOut.write(("\n===== " + new java.text.SimpleDateFormat("MM-dd HH:mm:ss",
                        java.util.Locale.US).format(new java.util.Date()) + " v" + version() + " =====\n")
                        .getBytes(StandardCharsets.UTF_8));
            } catch (Exception ignored) {
            }
            try (InputStream in = p.getInputStream()) {
                byte[] buf = new byte[4096];
                int n;
                while ((n = in.read(buf)) > 0) {
                    String s = new String(buf, 0, n, StandardCharsets.UTF_8).trim();
                    if (s.isEmpty()) continue;
                    Log.i(TAG, s);
                    synchronized (tail) {
                        tail.addLast(s);
                        while (tail.size() > 40) tail.removeFirst();
                    }
                    if (fileOut != null) {
                        try {
                            fileOut.write((s + "\n").getBytes(StandardCharsets.UTF_8));
                        } catch (Exception ignored) {
                        }
                    }
                }
            } catch (Exception ignored) {
            } finally {
                if (fileOut != null) {
                    try {
                        fileOut.close();
                    } catch (Exception ignored) {
                    }
                }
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

    /**
     * 内核必须是"可执行的 PIE"：e_entry != 0 且带 PT_INTERP。
     *
     * 用 -buildmode=c-shared 编出来的 .so 两条都不满足，exec 会直接失败，
     * 而界面只会一直显示"内核启动中…"，线上极难定位。所以拉起进程前先自检一次，
     * 把"打包模式错了"变成一句人话。作者：Holin
     */
    private static void assertExecutable(File f) throws Exception {
        byte[] h = new byte[64];
        int read;
        try (InputStream in = new java.io.FileInputStream(f)) {
            read = in.read(h);
        }
        if (read < 64) {
            throw new RuntimeException("内核文件不完整（头只有 " + read + " 字节）");
        }
        if (h[0] != 0x7f || h[1] != 'E' || h[2] != 'L' || h[3] != 'F') {
            throw new RuntimeException("内核不是 ELF 文件，安装包可能被改坏");
        }
        boolean is64 = h[4] == 2;
        long entry = is64 ? le(h, 24, 8) : le(h, 24, 4);
        long phoff = is64 ? le(h, 32, 8) : le(h, 28, 4);
        int phentsize = (int) (is64 ? le(h, 54, 2) : le(h, 42, 2));
        int phnum = (int) (is64 ? le(h, 56, 2) : le(h, 44, 2));
        if (entry == 0) {
            throw new RuntimeException("内核是共享库不是可执行文件（Entry=0），需用 -buildmode=pie 重编");
        }
        if (phnum <= 0 || phentsize <= 0) {
            throw new RuntimeException("内核 ELF 头异常（phnum=" + phnum + "）");
        }
        byte[] ph = new byte[phentsize * phnum];
        try (java.io.RandomAccessFile raf = new java.io.RandomAccessFile(f, "r")) {
            raf.seek(phoff);
            raf.readFully(ph);
        }
        boolean hasInterp = false;
        for (int i = 0; i < phnum; i++) {
            if (le(ph, i * phentsize, 4) == 3) {   // PT_INTERP
                hasInterp = true;
                break;
            }
        }
        if (!hasInterp) {
            throw new RuntimeException("内核缺少 PT_INTERP，系统无法执行（打包模式错误）");
        }
    }

    private static long le(byte[] b, int off, int len) {
        long v = 0;
        for (int i = len - 1; i >= 0; i--) {
            v = (v << 8) | (b[off + i] & 0xFF);
        }
        return v;
    }

    private static String version() {
        try {
            return com.holin.zaixia.BuildConfig.VERSION_NAME;
        } catch (Throwable t) {
            return "?";
        }
    }

    private static void copyFile(File from, File to) throws Exception {        try (InputStream in = new java.io.FileInputStream(from);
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
