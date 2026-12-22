// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​‌​​​​​‌‌​‌‌​​​‌‌​​​​‌​‌‌‌‌​​‌​‌​​​‌‌​​‌‌‌​​‌​​‌‌​​​​‌​‌‌​​‌‌‌​‌‌​‌‌​‌​‌‌​​‌​‌​‌‌​‌‌‌​​‌‌‌​‌​​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.content.Context;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.TextView;
import android.widget.Toast;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.fragment.app.Fragment;
import androidx.recyclerview.widget.LinearLayoutManager;
import androidx.recyclerview.widget.RecyclerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.Core;
import com.holin.zaixia.core.TaskItem;
import com.holin.zaixia.core.WatchLog;
import com.holin.zaixia.player.PlayerActivity;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * 即播页：上面是"最近观看"，下面是"任务里能播的文件"。
 *
 * 两个板块解决的是同一个需求的两端：
 *   最近观看 —— 我看过但没看完的，一键接着看（在线即看的主要落点）
 *   可播文件 —— 正在下载的，不用等下完就能播
 *
 * 为什么不合成一个列表：进度条、来源、点击行为都不一样，
 * 混排会让"点它到底是从头播还是接着播"变得不可预测。
 *
 * 作者：Holin
 */
public class PlayFragment extends Fragment implements PlayAdapter.Listener, WatchAdapter.OnAction {

    private static final long TICK = 3000;

    private RecyclerView list;
    private RecyclerView watchList;
    private View boxWatch;
    private View labelTasks;
    private TextView btnClearWatch;
    private View empty;
    private PlayAdapter adapter;
    private WatchAdapter watchAdapter;

    private final Handler ui = new Handler(Looper.getMainLooper());
    private final ExecutorService io = Executors.newCachedThreadPool();

    /** 最近观看是否为空，用于决定空态显不显示（两个板块都空才算空） */
    private boolean watchEmpty = true;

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
        return inflater.inflate(R.layout.fragment_play, container, false);
    }

    @Override
    public void onViewCreated(@NonNull View v, @Nullable Bundle savedInstanceState) {
        list = v.findViewById(R.id.list);
        watchList = v.findViewById(R.id.watchList);
        boxWatch = v.findViewById(R.id.boxWatch);
        labelTasks = v.findViewById(R.id.labelTasks);
        btnClearWatch = v.findViewById(R.id.btnClearWatch);
        empty = v.findViewById(R.id.empty);

        adapter = new PlayAdapter(this);
        list.setLayoutManager(new LinearLayoutManager(getContext()));
        list.setAdapter(adapter);

        watchAdapter = new WatchAdapter(this);
        watchList.setLayoutManager(new LinearLayoutManager(getContext(), LinearLayoutManager.HORIZONTAL, false));
        watchList.setAdapter(watchAdapter);

        btnClearWatch.setOnClickListener(x -> {
            if (getContext() == null) return;
            WatchLog.clear(requireContext());
            loadWatch();
            Toast.makeText(requireContext(), R.string.watch_clear_done, Toast.LENGTH_SHORT).show();
        });

        loadWatch();
        reload();
    }

    // -------------------------------------------------------------- 最近观看

    private void loadWatch() {
        if (!isAdded() || boxWatch == null) return;
        List<WatchLog.Item> items = WatchLog.list(requireContext());
        watchEmpty = items.isEmpty();
        watchAdapter.submit(items);
        boxWatch.setVisibility(watchEmpty ? View.GONE : View.VISIBLE);
        // 两个板块并存时才需要"可播文件"这个小标题，只有一块时是多余的
        if (labelTasks != null) {
            labelTasks.setVisibility(watchEmpty ? View.GONE : View.VISIBLE);
        }
        refreshEmpty();
    }

    @Override
    public void onOpen(WatchLog.Item it) {
        if (it == null || getContext() == null) return;
        PlayerActivity.start(requireContext(), it.url, it.title, it.online, it.cover, it.pos, it.alts);
    }

    @Override
    public void onRemove(WatchLog.Item it) {
        if (it == null || getContext() == null) return;
        WatchLog.remove(requireContext(), it.url);
        loadWatch();
        Toast.makeText(requireContext(), R.string.watch_removed, Toast.LENGTH_SHORT).show();
    }

    // -------------------------------------------------------------- 可播文件

    private void reload() {
        if (!isAdded() || list == null) return;
        final Context ctx = getContext();
        if (ctx == null) return;

        io.execute(() -> {
            try {
                if (!Core.get().isReady()) return;
                List<TaskItem> ts = Core.get().tasks();
                List<PlayAdapter.Item> out = new ArrayList<>();
                for (TaskItem t : ts) {
                    for (TaskItem.VFile f : t.videos()) {
                        out.add(new PlayAdapter.Item(t, f));
                    }
                }
                Collections.sort(out, (a, b) -> b.task.createdAt.compareTo(a.task.createdAt));
                ui.post(() -> bind(out));
            } catch (Exception ignored) {
            }
        });
    }

    private void bind(List<PlayAdapter.Item> items) {
        if (list == null || !isAdded()) return;
        adapter.submit(items);
        refreshEmpty();
        list.setVisibility(items.isEmpty() ? View.GONE : View.VISIBLE);
    }

    private void refreshEmpty() {
        if (empty == null) return;
        boolean none = watchEmpty && adapter.getItemCount() == 0;
        empty.setVisibility(none ? View.VISIBLE : View.GONE);
    }

    @Override
    public void onPlay(TaskItem t, TaskItem.VFile f) {
        if (getContext() == null) return;
        PlayerActivity.start(requireContext(), Core.get().playUrl(t.id, f.path), f.name);
    }

    @Override
    public void onResume() {
        super.onResume();
        loadWatch();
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
        list = null;
        watchList = null;
        boxWatch = null;
        labelTasks = null;
        btnClearWatch = null;
        empty = null;
        super.onDestroyView();
    }
}
