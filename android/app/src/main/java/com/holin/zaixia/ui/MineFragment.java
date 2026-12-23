package com.holin.zaixia.ui;

import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.PowerManager;
import android.os.SystemClock;
import android.provider.Settings;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.LinearLayout;
import android.widget.RadioButton;
import android.widget.RadioGroup;
import android.widget.TextView;
import android.widget.Toast;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.appcompat.app.AlertDialog;
import androidx.core.content.ContextCompat;
import androidx.fragment.app.Fragment;

import com.holin.zaixia.BuildConfig;
import com.holin.zaixia.MainActivity;
import com.holin.zaixia.R;
import com.holin.zaixia.core.Core;
import com.holin.zaixia.core.NetInfo;
import com.holin.zaixia.core.TaskItem;
import com.holin.zaixia.core.Track;
import com.holin.zaixia.core.Update;

import org.json.JSONObject;

import java.io.File;
import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * 我的：状态、目录、保活、清理。不堆设置项，能开箱就跑。
 * 作者：Holin
 */
public class MineFragment extends Fragment {

    private TextView tvCore, tvVer, tvDir, tvUpd, tvTrack, tvDiag, tvNet;
    private View dot;

    /** 内核等了多久还没起来（毫秒时间戳）；0 表示已经就绪 */
    private long coreWaitSince = 0;
    private static final int CORE_WAIT_SEC = 20;

    private final Handler ui = new Handler(Looper.getMainLooper());
    private final ExecutorService io = Executors.newCachedThreadPool();

    private final Runnable probe = new Runnable() {
        @Override
        public void run() {
            updateState();
            ui.postDelayed(this, 2000);
        }
    };

    @Nullable
    @Override
    public View onCreateView(@NonNull LayoutInflater inflater, @Nullable ViewGroup container,
                             @Nullable Bundle savedInstanceState) {
        return inflater.inflate(R.layout.fragment_mine, container, false);
    }

    @Override
    public void onViewCreated(@NonNull View v, @Nullable Bundle savedInstanceState) {
        tvCore = v.findViewById(R.id.tvCore);
        tvVer = v.findViewById(R.id.tvVer);
        tvDir = v.findViewById(R.id.tvDir);
        tvUpd = v.findViewById(R.id.tvUpd);
        tvTrack = v.findViewById(R.id.tvTrack);
        dot = v.findViewById(R.id.dot);

        tvVer.setText("在下 Zaixia · v" + BuildConfig.VERSION_NAME);

        File dir = requireContext().getExternalFilesDir(null);
        if (dir != null) {
            File d = new File(dir, "Downloads");
            tvDir.setText(d.getAbsolutePath().replace("/storage/emulated/0/", "内部存储/"));
        }

        v.findViewById(R.id.rowBattery).setOnClickListener(x -> askIgnoreBattery());
        v.findViewById(R.id.rowNet).setOnClickListener(x -> pickNetMode());
        tvNet = v.findViewById(R.id.tvNet);
        v.findViewById(R.id.rowClear).setOnClickListener(x -> clearDone());
        v.findViewById(R.id.rowDiag).setOnClickListener(x -> showDiag());
        tvDiag = v.findViewById(R.id.tvDiag);
        v.findViewById(R.id.rowTrack).setOnClickListener(x -> openTrackSetting());
        v.findViewById(R.id.rowDir).setOnClickListener(x -> toast("文件管理器里找 Android/data 下的这个目录"));
        v.findViewById(R.id.rowUpdate).setOnClickListener(x -> {
            // 先给个即时反馈：网络探活要 1~6 秒，光等着像没点上
            if (tvUpd != null) {
                tvUpd.setText("检查中…");
                tvUpd.setTextColor(ContextCompat.getColor(requireContext(), R.color.ink3));
            }
            if (getActivity() instanceof MainActivity) {
                ((MainActivity) getActivity()).manualCheckUpdate();
            } else {
                refreshUpdateBadge();
            }
        });

        refreshUpdateBadge();
        refreshTrack();
        refreshNet();
        updateState();
    }

    /** 网络档位：读内核探测结果，右侧显示当前档位。切页时由 Activity 调用 */
    public void refreshNet() {
        if (tvNet == null) return;
        io.execute(() -> {
            JSONObject p = null;
            try {
                // 进页面顺手把链路类型推一次，保证档位判断用的是当前网络
                NetInfo.push(requireContext().getApplicationContext());
                p = Core.get().netProfile();
            } catch (Exception ignored) {
            }
            final JSONObject prof = p;
            if (prof == null) return;
            ui.post(() -> {
                if (isAdded()) paintNet(prof);
            });
        });
    }

    private static String netModeCn(String m) {
        if ("conservative".equals(m)) return "保守";
        if ("standard".equals(m)) return "标准";
        if ("aggressive".equals(m)) return "激进";
        return "自动";
    }

    private void paintNet(JSONObject p) {
        if (tvNet == null || p == null) return;
        String mode = p.optString("mode", "auto");
        String eff = p.optString("effective", "");
        String label = netModeCn(mode);
        if (!eff.isEmpty() && !eff.equals(mode)) label += " → " + netModeCn(eff);
        tvNet.setText(label);
        tvNet.setTextColor(ContextCompat.getColor(requireContext(), R.color.blue));
    }

    /** 手动锁定网络档位。自动档靠链路类型 + RTT 判定，锁死后不随网络变化 */
    private void pickNetMode() {
        if (!isAdded()) return;
        io.execute(() -> {
            JSONObject p = null;
            String err = null;
            try {
                p = Core.get().netProfile();
            } catch (Exception e) {
                err = e.getMessage();
            }
            final JSONObject prof = p;
            final String e2 = err;
            ui.post(() -> {
                if (!isAdded()) return;
                if (prof == null) {
                    toast("内核还没就绪：" + (e2 == null ? "稍后再试" : e2));
                    return;
                }
                String mode = prof.optString("mode", "auto");
                String note = prof.optString("note", "");
                final String[] keys = {"auto", "conservative", "standard", "aggressive"};
                String[] items = {
                        "自动（按链路探测）",
                        "保守（移动网、少连接）",
                        "标准（家用宽带）",
                        "激进（有线、放开并发）"};
                int cur = 0;
                for (int i = 0; i < keys.length; i++) {
                    if (keys[i].equals(mode)) cur = i;
                }
                // 原生 AlertDialog 的标题是单行，副标题会被省略号吃掉；
                // 单选列表又不能和 message 共存，所以这里自己拼内容：说明 + RadioGroup
                Context ctx = requireContext();
                float dp = getResources().getDisplayMetrics().density;
                int p16 = (int) (16 * dp);
                int p8 = (int) (8 * dp);

                LinearLayout box = new LinearLayout(ctx);
                box.setOrientation(LinearLayout.VERTICAL);
                box.setPadding(p16, p8, p16, 0);

                TextView tip = new TextView(ctx);
                String tipText = "当前 " + netModeCn(mode)
                        + (note.isEmpty() ? "" : " · " + note)
                        + "\n拿不准就留自动，它会按链路类型和延迟自己定";
                tip.setText(tipText);
                tip.setTextSize(12.5f);
                tip.setTextColor(ContextCompat.getColor(ctx, R.color.ink3));
                tip.setLineSpacing(0, 1.2f);
                tip.setPadding(0, 0, 0, p8);
                box.addView(tip);

                final RadioGroup rg = new RadioGroup(ctx);
                for (int i = 0; i < items.length; i++) {
                    RadioButton rb = new RadioButton(ctx);
                    rb.setId(2000 + i);
                    rb.setText(items[i]);
                    rb.setTextSize(15f);
                    rb.setTextColor(ContextCompat.getColor(ctx, R.color.ink));
                    rb.setPadding(0, p8, 0, p8);
                    rg.addView(rb);
                }
                rg.check(2000 + cur);
                box.addView(rg);

                new AlertDialog.Builder(ctx)
                        .setTitle("网络档位")
                        .setView(box)
                        .setPositiveButton("确定", (dlg, w) -> {
                            int id = rg.getCheckedRadioButtonId();
                            if (id >= 2000 && id < 2000 + keys.length) applyNetMode(keys[id - 2000]);
                        })
                        .setNegativeButton("取消", null)
                        .show();
            });
        });
    }

    private void applyNetMode(String mode) {
        io.execute(() -> {
            JSONObject p = null;
            String err = null;
            try {
                p = Core.get().setNetMode(mode);
            } catch (Exception e) {
                err = e.getMessage();
            }
            final JSONObject prof = p;
            final String e2 = err;
            ui.post(() -> {
                if (!isAdded()) return;
                if (prof == null) {
                    toast("切换失败：" + (e2 == null ? "内核无响应" : e2));
                    return;
                }
                paintNet(prof);
                toast("已切到" + netModeCn(prof.optString("mode"))
                        + "：HTTP 连接 " + prof.optInt("httpConns")
                        + " / 并发 " + prof.optInt("maxRunning"));
            });
        });
    }

    /** 统计开关：默认开，用户可以关，关掉即刻停发 */
    private void refreshTrack() {
        if (tvTrack == null || !isAdded()) return;
        boolean on = Track.isOn();
        tvTrack.setText(on ? "已开启" : "已关闭");
        tvTrack.setTextColor(ContextCompat.getColor(requireContext(), on ? R.color.blue : R.color.ink3));
    }

    private void openTrackSetting() {
        if (!isAdded()) return;
        final boolean on = Track.isOn();
        new AlertDialog.Builder(requireContext())
                .setTitle("使用统计")
                .setMessage("收什么：机型、系统版本、App 版本、屏幕分辨率、语言、网络类型；"
                        + "启动、搜索词、建任务的协议类型、播放标题、崩溃位置。\n\n"
                        + "不收什么：通讯录、短信、通话记录、相册、麦克风、摄像头、任何位置信息；"
                        + "也不采集 IMEI、MAC、安卓 ID、手机号。这些字段服务端根本没有对应的表，"
                        + "多传也会被丢弃。\n\n"
                        + "设备号是一串随机字符，跟你本人和手机号无关，卸载重装就是新的。\n\n"
                        + "数据只用来知道哪个版本在崩、大家在搜什么、该先修哪台机型。")
                .setPositiveButton(on ? "关闭统计" : "开启统计", (d, w) -> {
                    Track.setOn(!on);
                    refreshTrack();
                    toast(on ? "已关闭，之后不再上报任何数据" : "已开启");
                })
                .setNegativeButton("知道了", null)
                .show();
    }

    /** 只读上次检查结果刷新右侧文字，不联网。手动检查结束后由 Activity 回调刷新。 */
    public void refreshUpdateBadge() {
        if (!isAdded() || tvUpd == null) return;
        Update.Info i = Update.cached(requireContext());
        if (i != null && i.hasNew && i.code > BuildConfig.VERSION_CODE) {
            tvUpd.setText("v" + i.version + " 可更新");
            tvUpd.setTextColor(ContextCompat.getColor(requireContext(), R.color.blue));
        } else if (i == null) {
            tvUpd.setText("点此检查");
            tvUpd.setTextColor(ContextCompat.getColor(requireContext(), R.color.ink3));
        } else {
            tvUpd.setText("v" + BuildConfig.VERSION_NAME + " 最新");
            tvUpd.setTextColor(ContextCompat.getColor(requireContext(), R.color.ink3));
        }
    }

    private void updateState() {
        if (!isAdded() || tvCore == null) return;
        boolean ok = Core.get().isReady();
        if (ok) {
            coreWaitSince = 0;
            tvCore.setText("内核运行中");
            tvCore.setTextColor(ContextCompat.getColor(requireContext(), R.color.ink2));
            tvCore.setOnClickListener(null);
        } else {
            // 内核起不来时以前一直是"启动中…"，用户只能干等。20 秒还没起来就说明有问题，给个重试。
            if (coreWaitSince == 0) coreWaitSince = SystemClock.elapsedRealtime();
            long waited = (SystemClock.elapsedRealtime() - coreWaitSince) / 1000;
            if (waited < CORE_WAIT_SEC) {
                tvCore.setText("内核启动中… " + waited + "s");
                tvCore.setTextColor(ContextCompat.getColor(requireContext(), R.color.ink2));
                tvCore.setOnClickListener(null);
            } else {
                // 起不来说明有具体原因（缺文件/无执行位/打包错误/端口被占），别再让用户干等一句话
                String err = Core.get().lastError();
                if (err == null) {
                    tvCore.setText("内核未就绪 · 点此重试");
                } else {
                    String shortErr = err.length() > 30 ? err.substring(0, 30) + "…" : err;
                    tvCore.setText("内核起不来：" + shortErr);
                }
                tvCore.setTextColor(ContextCompat.getColor(requireContext(), R.color.blue));
                tvCore.setOnClickListener(x -> {
                    String e = Core.get().lastError();
                    if (e != null) toast(e);
                    retryCore();
                });
            }
        }
        dot.setBackgroundTintList(android.content.res.ColorStateList.valueOf(
                ContextCompat.getColor(requireContext(), ok ? R.color.ok : R.color.ink3)));
    }

    /** 手动重试内核：解压/权限/存储这类问题修好后，不用重启 App */
    private void retryCore() {
        if (!isAdded()) return;
        final Context app = requireContext().getApplicationContext();
        tvCore.setText("正在重试…");
        tvCore.setOnClickListener(null);
        coreWaitSince = SystemClock.elapsedRealtime();
        io.execute(() -> {
            boolean ok = false;
            try {
                ok = Core.get().ensure(app);
            } catch (Throwable ignored) {
            }
            final boolean okF = ok;
            ui.post(() -> {
                if (!isAdded()) return;
                toast(okF ? "内核已就绪" : "还是没起来：检查存储空间后重试，或重装 App");
                updateState();
            });
        });
    }

    private void askIgnoreBattery() {
        if (getContext() == null) return;
        try {
            PowerManager pm = (PowerManager) requireContext().getSystemService(Context.POWER_SERVICE);
            if (pm != null && pm.isIgnoringBatteryOptimizations(requireContext().getPackageName())) {
                toast("已经在白名单里了");
                return;
            }
            Intent i = new Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS);
            i.setData(Uri.parse("package:" + requireContext().getPackageName()));
            startActivity(i);
        } catch (Exception e) {
            // 部分国产 ROM 屏蔽这个页面，退到电池优化列表
            try {
                startActivity(new Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS));
            } catch (Exception ignored) {
                toast("请在系统设置里手动允许后台运行");
            }
        }
    }

    private void clearDone() {
        if (getContext() == null) return;
        final Context ctx = requireContext();
        io.execute(() -> {
            try {
                List<TaskItem> ts = Core.get().tasks();
                int n = 0;
                for (TaskItem t : ts) {
                    if (t.isDone()) {
                        Core.get().delete(t.id);
                        n++;
                    }
                }
                final int cnt = n;
                ui.post(() -> toast(cnt > 0 ? "已清理 " + cnt + " 个任务" : "没有已完成的任务"));
            } catch (Exception e) {
                ui.post(() -> toast("清理失败：" + e.getMessage()));
            }
        });
    }

    /** 网络体检：把内核那侧的服务器表、节点表、Kad、端口摊开，出问题自己能看明白 */
    private void showDiag() {
        if (!isAdded()) return;
        if (tvDiag != null) tvDiag.setText("检测中…");
        final Context ctx = requireContext();
        io.execute(() -> {
            String text;
            String badge;
            try {
                org.json.JSONObject d = Core.get().ed2kStatus();
                int count = d.optInt("count", 0);
                long bytes = d.optLong("bytes", 0);
                boolean nodes = d.optBoolean("nodesExist", false);
                long nodesSize = d.optLong("nodesSize", 0);
                org.json.JSONObject kad = d.optJSONObject("kad");
                int tcp = d.optInt("listenPort", 0);
                int udp = d.optInt("udpPort", 0);
                String err = d.optString("error", "");

                StringBuilder sb = new StringBuilder();
                sb.append("服务器    ");
                sb.append(count > 0 ? count + " 个（" + fmtBytes(bytes) + "）" : "还没拿到");
                sb.append("\n\n节点表    ").append(nodes ? fmtBytes(nodesSize) + " 已就绪" : "还没拿到");
                sb.append("\n\nKad 节点  ");
                if (kad == null) {
                    sb.append("未启动，建一个 ed2k 任务后开始");
                } else {
                    sb.append(kad.optInt("liveNodes", 0)).append(" 在线 / ")
                            .append(kad.optInt("knownNodes", 0)).append(" 已知");
                }
                sb.append("\n\n监听端口  TCP ").append(tcp).append(" · UDP ").append(udp);
                sb.append("\n\n外网连通  ");
                if (kad == null) {
                    sb.append("待测");
                } else {
                    sb.append(kad.optBoolean("firewalled", true)
                            ? "受限：手机不走端口映射，多数是 Low ID，慢一些但能下完"
                            : "直连：High ID");
                }
                if (!err.isEmpty()) {
                    sb.append("\n\n上次拉取失败\n").append(err);
                }
                text = sb.toString();
                badge = (count > 0 && nodes) ? "正常" : "待测";
            } catch (Exception e) {
                text = "内核没响应，稍后再试。\n\n" + e.getMessage();
                badge = "异常";
            }
            final String t = text;
            final String b = badge;
            ui.post(() -> {
                if (!isAdded()) return;
                if (tvDiag != null) {
                    tvDiag.setText(b);
                    tvDiag.setTextColor(ContextCompat.getColor(ctx,
                            "正常".equals(b) ? R.color.blue : R.color.ink3));
                }
                new AlertDialog.Builder(ctx)
                        .setTitle("电驴网络体检")
                        .setMessage(t)
                        .setPositiveButton("知道了", null)
                        .show();
            });
        });
    }

    private static String fmtBytes(long n) {
        if (n < 1024) return n + " B";
        if (n < 1024 * 1024) return String.format(java.util.Locale.US, "%.1f KB", n / 1024.0);
        return String.format(java.util.Locale.US, "%.1f MB", n / 1048576.0);
    }

    private void toast(String s) {
        if (isAdded()) Toast.makeText(requireContext(), s, Toast.LENGTH_SHORT).show();
    }

    @Override
    public void onResume() {
        super.onResume();
        refreshUpdateBadge();
        ui.removeCallbacks(probe);
        ui.post(probe);
    }

    @Override
    public void onPause() {
        super.onPause();
        ui.removeCallbacks(probe);
    }

    @Override
    public void onDestroyView() {
        ui.removeCallbacks(probe);
        tvCore = null;
        dot = null;
        super.onDestroyView();
    }
}
