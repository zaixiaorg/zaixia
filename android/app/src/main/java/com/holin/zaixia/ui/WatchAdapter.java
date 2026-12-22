// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​‌​‌‌‌​‌‌​​​​‌​‌‌‌​‌​​​‌‌​​​‌‌​‌‌​‌​​​​‌​​​​​‌​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​‌​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.ImageView;
import android.widget.ProgressBar;
import android.widget.TextView;

import androidx.annotation.NonNull;
import androidx.recyclerview.widget.RecyclerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.WatchLog;
import com.holin.zaixia.util.Thumbs;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;

/**
 * 最近观看横向列表（作者：Holin）。
 *
 * 普通 RecyclerView 而不是 ListAdapter：这里最多 12 条，全量重绘比算 diff 更省事，
 * 也更不会出现"进度变了但没刷新"的尴尬。
 *
 * 作者：Holin
 */
public class WatchAdapter extends RecyclerView.Adapter<WatchAdapter.VH> {

    public interface OnAction {
        void onOpen(WatchLog.Item item);

        void onRemove(WatchLog.Item item);
    }

    private static final int COVER_W = 312;   // 104dp @3x
    private static final int COVER_H = 414;   // 138dp @3x

    private final List<WatchLog.Item> data = new ArrayList<>();
    private final OnAction action;

    public WatchAdapter(OnAction action) {
        this.action = action;
    }

    public void submit(List<WatchLog.Item> items) {
        data.clear();
        if (items != null) {
            List<WatchLog.Item> cp = new ArrayList<>(items);
            Collections.sort(cp, (a, b) -> Long.compare(b.at, a.at));
            data.addAll(cp);
        }
        notifyDataSetChanged();
    }

    @NonNull
    @Override
    public VH onCreateViewHolder(@NonNull ViewGroup parent, int viewType) {
        return new VH(LayoutInflater.from(parent.getContext())
                .inflate(R.layout.item_watch, parent, false));
    }

    @Override
    public void onBindViewHolder(@NonNull VH h, int position) {
        WatchLog.Item it = data.get(position);

        h.name.setText(it.title);
        h.progress.setText(it.progressText());
        h.pb.setProgress(it.pct());
        h.letter.setText(it.title.isEmpty() ? "" : it.title.substring(0, 1));
        Thumbs.load(h.cover, R.id.tag_thumb, it.cover, COVER_W, COVER_H);

        h.itemView.setOnClickListener(v -> {
            if (action != null) action.onOpen(it);
        });
        h.itemView.setOnLongClickListener(v -> {
            if (action != null) action.onRemove(it);
            return true;
        });
    }

    @Override
    public int getItemCount() {
        return data.size();
    }

    static class VH extends RecyclerView.ViewHolder {
        final ImageView cover;
        final TextView letter;
        final TextView name;
        final TextView progress;
        final ProgressBar pb;

        VH(@NonNull View v) {
            super(v);
            cover = v.findViewById(R.id.ivCover);
            letter = v.findViewById(R.id.tvLetter);
            name = v.findViewById(R.id.tvName);
            progress = v.findViewById(R.id.tvProgress);
            pb = v.findViewById(R.id.pbWatch);
        }
    }
}
