// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​‌​‌​​​‌‌​​​​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌​​​​​‌​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​‌​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.content.Context;
import android.content.res.ColorStateList;
import android.graphics.Color;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.ProgressBar;
import android.widget.TextView;

import androidx.annotation.NonNull;
import androidx.core.content.ContextCompat;
import androidx.recyclerview.widget.RecyclerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.TaskItem;
import com.holin.zaixia.util.Fmt;

import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

/**
 * 任务卡。一块卡上要同时说清三件事：叫什么、到哪了、现在能不能看。
 * 作者：Holin
 */
public class TaskAdapter extends RecyclerView.Adapter<TaskAdapter.VH> {

    public interface Listener {
        void onPlay(TaskItem t, TaskItem.VFile f);

        void onToggle(TaskItem t);

        void onDelete(TaskItem t);
    }

    private final List<TaskItem> data = new ArrayList<>();
    private final Listener listener;

    public TaskAdapter(Listener l) {
        this.listener = l;
    }

    public void submit(List<TaskItem> list) {
        data.clear();
        if (list != null) data.addAll(list);
        notifyDataSetChanged();
    }

    @NonNull
    @Override
    public VH onCreateViewHolder(@NonNull ViewGroup parent, int viewType) {
        View v = LayoutInflater.from(parent.getContext())
                .inflate(R.layout.item_task, parent, false);
        return new VH(v);
    }

    @Override
    public void onBindViewHolder(@NonNull VH h, int pos) {
        TaskItem t = data.get(pos);
        Context c = h.itemView.getContext();

        h.name.setText(t.name);
        h.state.setText(stateText(t));

        int color = stateColor(c, t);
        h.state.setTextColor(color);
        h.state.setBackgroundTintList(ColorStateList.valueOf(withAlpha(color, 0.10f)));

        h.bar.setProgress(t.permille());
        h.bar.setProgressTintList(ColorStateList.valueOf(color));
        h.bar.setVisibility(t.isDone() ? View.GONE : View.VISIBLE);

        h.sub.setText(subText(t));

        // 播放：有视频轨才给，完成态也能播
        TaskItem.VFile v = t.mainVideo();
        if (v != null) {
            h.play.setVisibility(View.VISIBLE);
            h.play.setText(t.isDone() ? "播放" : "边下边播");
            h.play.setOnClickListener(x -> listener.onPlay(t, v));
        } else {
            h.play.setVisibility(View.GONE);
        }

        if (t.isDone()) {
            h.toggle.setVisibility(View.GONE);
        } else {
            h.toggle.setVisibility(View.VISIBLE);
            h.toggle.setText(t.isPaused() || t.isError() ? "继续" : "暂停");
            h.toggle.setOnClickListener(x -> listener.onToggle(t));
        }

        h.delete.setOnClickListener(x -> listener.onDelete(t));
    }

    @Override
    public int getItemCount() {
        return data.size();
    }

    private static String stateText(TaskItem t) {
        // 磁力有两段"看着像卡死、其实在干活"的阶段，必须和"下载中"分开说
        if (t.isWaitingMeta()) return "找节点";
        if (t.isWaitingPeers()) return "等数据";
        switch (t.status) {
            case "running":
                if (t.speed <= 0 && t.downloaded > 0) return "无速度";
                return "下载中";
            case "wait":
                return "排队中";
            case "ready":
                return "准备中";
            case "pause":
                return "已暂停";
            case "error":
                return "出错";
            case "done":
                return "已完成";
            default:
                return t.status;
        }
    }

    private static int stateColor(Context c, TaskItem t) {
        if (t.isDone()) return ContextCompat.getColor(c, R.color.ok);
        if (t.isError()) return ContextCompat.getColor(c, R.color.warn);
        if (t.isPaused()) return ContextCompat.getColor(c, R.color.ink2);
        if (t.isWaitingMeta() || t.isWaitingPeers()) return ContextCompat.getColor(c, R.color.warn);
        return ContextCompat.getColor(c, R.color.blue);
    }

    private static String subText(TaskItem t) {
        String total = t.size > 0 ? Fmt.size(t.size) : "大小待定";
        if (t.isError()) {
            return errorHint(t);
        }
        if (t.isDone()) {
            return "已完成 · " + total;
        }
        if (t.isPaused()) {
            return "已暂停 · " + Fmt.size(t.downloaded) + " / " + total;
        }
        if (t.isWaitingMeta()) {
            // 这一段最容易被当成"没在工作"：说清在等什么，并把已连节点数摆出来
            String nodes = t.peersTotal > 0 ? "已连 " + t.peersTotal + " 个节点" : "还没连上节点";
            return "正在通过 DHT / Tracker 找节点，" + nodes + "；热门资源约 10~60 秒";
        }
        if (t.isWaitingPeers()) {
            return "已拿到种子 · " + total + " · 节点 " + t.peersTotal
                    + (t.peersSeeders > 0 ? "（种子 " + t.peersSeeders + "）" : "") + "，还没回源";
        }
        StringBuilder sb = new StringBuilder();
        sb.append(Fmt.size(t.downloaded)).append(" / ").append(total);
        String sp = Fmt.speed(t.speed);
        if (!sp.isEmpty()) sb.append(" · ").append(sp);
        String eta = Fmt.eta(t.size, t.downloaded, t.speed);
        if (!eta.isEmpty()) sb.append(" · 剩 ").append(eta);
        if ("bt".equals(t.protocol) && t.peersTotal > 0) sb.append(" · 节点 ").append(t.peersTotal);
        return sb.toString();
    }

    /** 内核回的是英文原文，常见几种翻成人话，其余原样透出。 */
    private static String errorHint(TaskItem t) {
        String e = t.errorText == null ? "" : t.errorText.trim();
        if (e.isEmpty()) return "下载出错，点继续重试";
        String low = e.toLowerCase(Locale.ROOT);
        if (low.contains("already active")) return "这个资源已经在列表里了";
        if (low.contains("timeout") || low.contains("deadline")) return "连接超时，点继续重试";
        if (low.contains("no space")) return "存储空间不足";
        if (low.contains("permission")) return "没有写入权限，去「我的」换下载目录";
        return e;
    }

    private static int withAlpha(int color, float alpha) {
        return Color.argb((int) (alpha * 255), Color.red(color), Color.green(color), Color.blue(color));
    }

    static class VH extends RecyclerView.ViewHolder {
        final TextView name, state, sub, play, toggle, delete;
        final ProgressBar bar;

        VH(@NonNull View v) {
            super(v);
            name = v.findViewById(R.id.tvName);
            state = v.findViewById(R.id.tvState);
            sub = v.findViewById(R.id.tvSub);
            play = v.findViewById(R.id.btnPlay);
            toggle = v.findViewById(R.id.btnToggle);
            delete = v.findViewById(R.id.btnDelete);
            bar = v.findViewById(R.id.bar);
        }
    }
}
