// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​‌​​​​​‌‌​‌‌​​​‌‌​​​​‌​‌‌‌‌​​‌​‌​​​​​‌​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​‌​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.content.Context;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.TextView;

import androidx.annotation.NonNull;
import androidx.recyclerview.widget.RecyclerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.TaskItem;
import com.holin.zaixia.util.Fmt;

import java.util.ArrayList;
import java.util.List;

/**
 * 可播片段列表。数据来自任务的视频轨，不另建索引——内核那边已经有全部信息了。
 * 作者：Holin
 */
public class PlayAdapter extends RecyclerView.Adapter<PlayAdapter.VH> {

    public interface Listener {
        void onPlay(TaskItem t, TaskItem.VFile f);
    }

    public static class Item {
        public final TaskItem task;
        public final TaskItem.VFile file;

        public Item(TaskItem t, TaskItem.VFile f) {
            this.task = t;
            this.file = f;
        }
    }

    private final List<Item> data = new ArrayList<>();
    private final Listener listener;

    public PlayAdapter(Listener l) {
        this.listener = l;
    }

    public void submit(List<Item> list) {
        data.clear();
        if (list != null) data.addAll(list);
        notifyDataSetChanged();
    }

    @NonNull
    @Override
    public VH onCreateViewHolder(@NonNull ViewGroup parent, int viewType) {
        View v = LayoutInflater.from(parent.getContext())
                .inflate(R.layout.item_play, parent, false);
        return new VH(v);
    }

    @Override
    public void onBindViewHolder(@NonNull VH h, int pos) {
        Item it = data.get(pos);
        Context c = h.itemView.getContext();
        h.name.setText(it.file.name);
        h.sub.setText(sub(it));
        h.play.setOnClickListener(v -> listener.onPlay(it.task, it.file));
    }

    private static String sub(Item it) {
        TaskItem t = it.task;
        StringBuilder sb = new StringBuilder();
        switch (t.status) {
            case "done":
                sb.append("已下完");
                break;
            case "pause":
                sb.append("已暂停");
                break;
            case "error":
                sb.append("出错");
                break;
            default:
                sb.append("下载中 ").append(t.permille() / 10).append("%");
                break;
        }
        if (it.file.size > 0) {
            sb.append(" · ").append(Fmt.size(it.file.size));
        }
        if (!t.isDone() && t.speed > 0) {
            String sp = Fmt.speed(t.speed);
            if (!sp.isEmpty()) sb.append(" · ").append(sp);
        }
        return sb.toString();
    }

    @Override
    public int getItemCount() {
        return data.size();
    }

    static class VH extends RecyclerView.ViewHolder {
        final TextView name, sub, play;

        VH(@NonNull View v) {
            super(v);
            name = v.findViewById(R.id.tvName);
            sub = v.findViewById(R.id.tvSub);
            play = v.findViewById(R.id.btnPlay);
        }
    }
}
