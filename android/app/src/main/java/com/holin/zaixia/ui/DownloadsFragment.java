// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​​​‌​​​‌‌​‌‌‌‌​‌‌‌​‌‌‌​‌‌​‌‌‌​​‌‌​‌‌​​​‌‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌‌​​‌‌​‌​​​‌‌​​‌‌‌​​‌​​‌‌​​​​‌​‌‌​​‌‌‌​‌‌​‌‌​‌​‌‌​​‌​‌​‌‌​‌‌‌​​‌‌‌​‌​​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.Manifest;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.TextUtils;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.view.inputmethod.EditorInfo;
import android.view.inputmethod.InputMethodManager;
import android.widget.EditText;
import android.widget.TextView;
import android.widget.Toast;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.appcompat.app.AlertDialog;
import androidx.core.content.ContextCompat;
import androidx.fragment.app.Fragment;
import androidx.recyclerview.widget.LinearLayoutManager;
import androidx.recyclerview.widget.RecyclerView;
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout;

import com.holin.zaixia.R;
import com.holin.zaixia.core.Core;
import com.holin.zaixia.core.TaskItem;
import com.holin.zaixia.core.Track;
import com.holin.zaixia.player.PlayerActivity;
import com.holin.zaixia.util.Fmt;
import com.holin.zaixia.util.Links;

import org.json.JSONObject;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * 下载页：首屏就是粘贴框 + 任务列表。
 *
 * 移动端 90% 的动作是「别处复制 → 打开 → 粘贴 → 开始」，所以粘贴框不藏、
 * 不折叠、不放进二级页。列表每 2.5 秒拉一次，界面永远是活的。
 *
 * 作者：Holin
 */
public class DownloadsFragment extends Fragment implements TaskAdapter.Listener {

    private static final long TICK = 2500;

    private EditText etUrl;
    private SwipeRefreshLayout refresh;
    private RecyclerView list;
    private View empty;
    private TextView tvSpeed;
    private TextView tvEmptyDesc;

    /** 内核正在启动（ensure 是阻塞的，别让每 2.5 秒的轮询排一队去等） */
    private volatile boolean coreStarting = false;
    /** 是否已经拿到过一次任务列表；没拿到过时内核没起来就先显空态，别留白屏 */
    private volatile boolean hasData = false;

    private TaskAdapter adapter;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final ExecutorService io = Executors.newCachedThreadPool();
    private String pendingUrl;

    private final Runnable tick = new Runnable() {
        @Override
        public void run() {
            reload();
            ui.postDelayed(this, TICK);
        }
    };

    @Nullable
    @Override
    public View onCreateView(@NonNull LayoutInflater inflater, @Nullable ViewGroup container,
                             @Nullable Bundle savedInstanceState) {
        return inflater.inflate(R.layout.fragment_downloads, container, false);
    }

    @Override
    public void onViewCreated(@NonNull View v, @Nullable Bundle savedInstanceState) {
        etUrl = v.findViewById(R.id.etUrl);
        refresh = v.findViewById(R.id.refresh);
        list = v.findViewById(R.id.list);
        empty = v.findViewById(R.id.empty);
        tvSpeed = v.findViewById(R.id.tvTotalSpeed);
        tvEmptyDesc = v.findViewById(R.id.tvEmptyDesc);

        adapter = new TaskAdapter(this);
        list.setLayoutManager(new LinearLayoutManager(getContext()));
        list.setAdapter(adapter);

        v.findViewById(R.id.btnPaste).setOnClickListener(x -> doPaste());
        v.findViewById(R.id.btnStart).setOnClickListener(x -> doStart());

        etUrl.setOnEditorActionListener((tv, actionId, ev) -> {
            if (actionId == EditorInfo.IME_ACTION_GO) {
                doStart();
                return true;
            }
            return false;
        });

        refresh.setColorSchemeColors(ContextCompat.getColor(requireContext(), R.color.blue));
        refresh.setOnRefreshListener(this::reload);

        askNotification();

        if (!TextUtils.isEmpty(pendingUrl)) {
            String u = pendingUrl;
            pendingUrl = null;
            etUrl.setText(u);
            doStart();
        } else {
            // 进页面就把剪贴板里的链接递上来，省一次点击
            autoFillFromClipboard();
        }

        reload();
    }

    private void askNotification() {
        if (Build.VERSION.SDK_INT >= 33 && getActivity() != null) {
            if (ContextCompat.checkSelfPermission(requireContext(), Manifest.permission.POST_NOTIFICATIONS)
                    != PackageManager.PERMISSION_GRANTED) {
                requestPermissions(new String[]{Manifest.permission.POST_NOTIFICATIONS}, 91);
            }
        }
    }

    /** 剪贴板里有链接就填进去，但不自动开始——跑错东西比多点一次更烦人。 */
    private void autoFillFromClipboard() {
        try {
            ClipboardManager cm = (ClipboardManager) requireContext()
                    .getSystemService(Context.CLIPBOARD_SERVICE);
            if (cm == null || !cm.hasPrimaryClip()) return;
            ClipData d = cm.getPrimaryClip();
            if (d == null || d.getItemCount() == 0) return;
            CharSequence s = d.getItemAt(0).coerceToText(requireContext());
            if (s == null) return;
            String link = Links.pick(s.toString());
            if (Links.looksLikeLink(link) && etUrl.getText().length() == 0) {
                etUrl.setText(link);
            }
        } catch (Exception ignored) {
        }
    }

    private void doPaste() {
        try {
            ClipboardManager cm = (ClipboardManager) requireContext()
                    .getSystemService(Context.CLIPBOARD_SERVICE);
            if (cm == null || !cm.hasPrimaryClip()) {
                toast("剪贴板是空的");
                return;
            }
            ClipData d = cm.getPrimaryClip();
            if (d == null || d.getItemCount() == 0) return;
            CharSequence s = d.getItemAt(0).coerceToText(requireContext());
            if (s == null) return;
            etUrl.setText(Links.pick(s.toString()));
            etUrl.setSelection(etUrl.getText().length());
        } catch (Exception e) {
            toast("读取剪贴板失败");
        }
    }

    private void doStart() {
        final String url = etUrl.getText().toString().trim();
        if (url.isEmpty()) {
            toast("先粘贴一个链接");
            return;
        }
        if (!Links.looksLikeLink(url)) {
            toast("这个不像下载链接");
            return;
        }
        final Context ctx = getContext();
        if (ctx == null) return;

        etUrl.setText("");
        hideKeyboard();
        toast("已提交，正在解析");

        io.execute(() -> {
            try {
                if (!Core.get().ensure(ctx)) {
                    ui.post(() -> toast("内核还没起来，稍等几秒再试"));
                    return;
                }
                Core.get().addTask(url);
                // 只记协议类型，不记链接、不记文件名
                Track.down(kindOf(url));
                ui.post(this::reload);
            } catch (Exception e) {
                ui.post(() -> {
                    toast("添加失败：" + e.getMessage());
                    if (etUrl != null && etUrl.getText().length() == 0) etUrl.setText(url);
                });
            }
        });
    }

    /** 只区分协议类型用于统计，不保留链接本身 */
    private static String kindOf(String u) {
        if (u == null) return "other";
        String s = u.trim();
        if (s.regionMatches(true, 0, "magnet:", 0, 7)) return "magnet";
        if (s.regionMatches(true, 0, "ed2k:", 0, 5)) return "ed2k";
        if (s.regionMatches(true, 0, "thunder:", 0, 8)) return "thunder";
        if (s.regionMatches(true, 0, "ftp://", 0, 6)
                || s.regionMatches(true, 0, "ftps://", 0, 7)) return "ftp";
        if (s.regionMatches(true, 0, "http://", 0, 7)
                || s.regionMatches(true, 0, "https://", 0, 8)) return "http";
        return "other";
    }

    private void hideKeyboard() {
        View v = getView();
        if (v == null) return;
        InputMethodManager im = (InputMethodManager) requireContext()
                .getSystemService(Context.INPUT_METHOD_SERVICE);
        if (im != null) im.hideSoftInputFromWindow(v.getWindowToken(), 0);
    }

    private void reload() {
        if (!isAdded() || list == null) return;
        final Context ctx = getContext();
        if (ctx == null) return;

        io.execute(() -> {
            try {
                if (!Core.get().isReady()) {
                    // ensure() 最多阻塞 60 秒。老写法在这里直接 return，界面就一直是白的——
                    // 用户看到的是"下载页什么都没有"，不是"内核在启动"。内核起不来时更是一直白着。
                    if (!coreStarting) {
                        coreStarting = true;
                        boolean ok;
                        try {
                            ok = Core.get().ensure(ctx);
                        } finally {
                            coreStarting = false;
                        }
                        if (!ok) {
                            ui.post(() -> showCoreDown());
                            return;
                        }
                    } else {
                        // 正在启动，先把空态显示出来，别留白屏；顺手说清在等什么
                        ui.post(() -> {
                            if (!hasData) bind(Collections.emptyList());
                            if (tvEmptyDesc != null && !Core.get().isReady()) {
                                tvEmptyDesc.setText("下载内核启动中…首次安装要解压内核，约 2~5 秒");
                            }
                        });
                        return;
                    }
                }
                List<TaskItem> ts = Core.get().tasks();
                // 节点数单独取：磁力卡 0 B 时用户要看到"到底连上几个节点"，
                // 这个请求失败不影响任务列表（内核侧有缓存与超时）。
                try {
                    JSONObject pm = Core.get().peers();
                    for (TaskItem t : ts) {
                        JSONObject p = pm.optJSONObject(t.id);
                        if (p == null) continue;
                        t.peersTotal = p.optInt("total", 0);
                        t.peersActive = p.optInt("active", 0);
                        t.peersSeeders = p.optInt("seeders", 0);
                    }
                } catch (Exception ignored) {
                }
                // createdAt 是 ISO8601，字典序倒排即最新在前
                Collections.sort(ts, (a, b) -> b.createdAt.compareTo(a.createdAt));
                ui.post(() -> bind(ts));
            } catch (Exception ignored) {
                // 内核重启中会短暂失败，下一轮自然恢复
            }
        });
    }

    /** 内核没起来：不装作没事，也不留白屏 */
    private void showCoreDown() {
        if (!isAdded() || list == null) return;
        bind(Collections.emptyList());
        if (tvEmptyDesc != null) {
            tvEmptyDesc.setText("下载内核没起来。点右上角下拉刷新重试；还是不行去「我的」看内核状态。");
        }
    }

    private void bind(List<TaskItem> ts) {
        if (list == null || !isAdded()) return;
        hasData = true;
        adapter.submit(ts);

        boolean none = ts.isEmpty();
        empty.setVisibility(none ? View.VISIBLE : View.GONE);
        list.setVisibility(none ? View.GONE : View.VISIBLE);
        if (none && tvEmptyDesc != null && Core.get().isReady()) {
            // 内核回来了要把上次的失败文案收回去
            tvEmptyDesc.setText(R.string.dl_empty_desc);
        }

        long speed = 0;
        for (TaskItem t : ts) {
            if (t.isRunning()) speed += t.speed;
        }
        tvSpeed.setText(speed > 0 ? Fmt.speed(speed) : "");
        refresh.setRefreshing(false);
    }

    /** 供 MainActivity 在收到磁力链接/分享文本时直接投喂。 */
    public void fillAndStart(String url) {
        if (etUrl == null) {
            pendingUrl = url;
            return;
        }
        etUrl.setText(url);
        doStart();
    }

    // ------------------------------------------------------------ 列表交互

    @Override
    public void onPlay(TaskItem t, TaskItem.VFile f) {
        if (getContext() == null) return;
        String url = Core.get().playUrl(t.id, f.path);
        PlayerActivity.start(requireContext(), url, f.name);
    }

    @Override
    public void onToggle(TaskItem t) {
        final Context ctx = getContext();
        if (ctx == null) return;
        io.execute(() -> {
            try {
                if (t.isRunning()) {
                    Core.get().pause(t.id);
                } else {
                    Core.get().resume(t.id);
                }
                ui.post(this::reload);
            } catch (Exception e) {
                ui.post(() -> toast("操作失败：" + e.getMessage()));
            }
        });
    }

    @Override
    public void onDelete(TaskItem t) {
        if (getContext() == null) return;
        new AlertDialog.Builder(requireContext())
                .setTitle("删除任务")
                .setMessage("「" + t.name + "」\n已下载的文件会一起删掉。")
                .setNegativeButton("取消", null)
                .setPositiveButton("删除", (d, w) -> io.execute(() -> {
                    try {
                        Core.get().delete(t.id);
                        ui.post(this::reload);
                    } catch (Exception e) {
                        ui.post(() -> toast("删除失败：" + e.getMessage()));
                    }
                }))
                .show();
    }

    private void toast(String s) {
        if (isAdded()) {
            Toast.makeText(requireContext(), s, Toast.LENGTH_SHORT).show();
        }
    }

    @Override
    public void onResume() {
        super.onResume();
        ui.removeCallbacks(tick);
        ui.post(tick);
    }

    @Override
    public void onPause() {
        super.onPause();
        ui.removeCallbacks(tick);
    }

    @Override
    public void onDestroyView() {
        ui.removeCallbacks(tick);
        etUrl = null;
        list = null;
        empty = null;
        refresh = null;
        tvSpeed = null;
        super.onDestroyView();
    }
}
