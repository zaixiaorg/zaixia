// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌​​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​‌​‌​​‌‌​‌‌​​‌​‌​‌‌‌​​‌​​‌‌‌​‌‌​​‌‌​‌​​‌​‌‌​​​‌‌​‌‌​​‌​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.core;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Intent;
import android.os.Build;
import android.os.IBinder;

import com.holin.zaixia.MainActivity;
import com.holin.zaixia.R;
import com.holin.zaixia.util.Fmt;

import java.util.List;

/**
 * 内核托管服务。
 *
 * 为什么一定要前台服务：安卓会把后台进程当垃圾收掉，下载器一熄屏就断线是
 * 最致命的体验问题。挂在通知栏上既保证不被回收，也让用户随时看得到进度。
 *
 * 作者：Holin
 */
public class CoreService extends Service {

    public static final String CHANNEL = "zaixia_core";
    public static final int NOTI_ID = 1001;

    private volatile boolean coreOk = false;
    private Thread ticker;

    @Override
    public void onCreate() {
        super.onCreate();
        createChannel();
        startForeground(NOTI_ID, build("内核启动中…", "正在准备下载引擎"));
        bootCore();
        startTicker();
    }

    private void bootCore() {
        Thread t = new Thread(() -> {
            boolean ok = Core.get().ensure(getApplicationContext());
            coreOk = ok;
            notify(build(ok ? "在下 · 内核运行中" : "在下 · 内核启动失败",
                    ok ? "下载任务在后台持续进行" : "请检查设备是否为 64 位 ARM"));
        }, "zaixia-core-boot");
        t.setDaemon(true);
        t.start();
    }

    /** 每 3 秒把总速度刷到通知栏，锁屏也能看到有没有在跑。 */
    private void startTicker() {
        ticker = new Thread(() -> {
            int beat = 0;
            while (!Thread.currentThread().isInterrupted()) {
                try {
                    Thread.sleep(3000);
                } catch (InterruptedException e) {
                    return;
                }

                // 30 分钟一次在线心跳（600 × 3 秒）。前台服务在跑，用户就是真在用
                if (++beat >= 600) {
                    beat = 0;
                    Track.heartbeat();
                }

                if (!coreOk || !Core.get().isReady()) continue;
                try {
                    List<TaskItem> ts = Core.get().tasks();
                    int running = 0;
                    long speed = 0;
                    for (TaskItem t : ts) {
                        if (t.isRunning()) {
                            running++;
                            speed += t.speed;
                        }
                    }
                    if (running == 0) {
                        notify(build("在下 · 待命中", ts.isEmpty() ? "没有进行中的任务" : "共 " + ts.size() + " 个任务"));
                    } else {
                        notify(build("正在下载 " + running + " 个任务",
                                speed > 0 ? Fmt.speed(speed) : "连接中…"));
                    }
                } catch (Exception ignored) {
                    // 内核短暂不可用属正常，下一轮再试
                }
            }
        }, "zaixia-noti-ticker");
        ticker.setDaemon(true);
        ticker.start();
    }

    private void createChannel() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return;
        NotificationManager nm = getSystemService(NotificationManager.class);
        if (nm == null) return;
        NotificationChannel ch = new NotificationChannel(
                CHANNEL, "下载服务", NotificationManager.IMPORTANCE_LOW);
        ch.setDescription("保持下载内核在后台运行");
        ch.setShowBadge(false);
        ch.setSound(null, null);
        nm.createNotificationChannel(ch);
    }

    private Notification build(String title, String text) {
        Intent i = new Intent(this, MainActivity.class);
        i.setFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent pi = PendingIntent.getActivity(
                this, 0, i,
                Build.VERSION.SDK_INT >= Build.VERSION_CODES.M
                        ? PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT
                        : PendingIntent.FLAG_UPDATE_CURRENT);

        Notification.Builder b = Build.VERSION.SDK_INT >= Build.VERSION_CODES.O
                ? new Notification.Builder(this, CHANNEL)
                : new Notification.Builder(this);
        b.setContentTitle(title)
                .setContentText(text)
                .setSmallIcon(R.mipmap.ic_launcher)
                .setContentIntent(pi)
                .setOngoing(true)
                .setOnlyAlertOnce(true)
                .setShowWhen(false);
        return b.build();
    }

    private void notify(Notification n) {
        NotificationManager nm = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        if (nm != null) nm.notify(NOTI_ID, n);
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        return START_STICKY;
    }

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    @Override
    public void onDestroy() {
        if (ticker != null) ticker.interrupt();
        Core.get().shutdown();
        super.onDestroy();
    }
}
