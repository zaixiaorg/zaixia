// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​‌​‌‌​​‌‌​‌‌‌‌​‌‌​​‌​​​‌​​​​​‌​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​‌​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.content.Context;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.ImageView;
import android.widget.TextView;

import androidx.annotation.NonNull;
import androidx.recyclerview.widget.DiffUtil;
import androidx.recyclerview.widget.ListAdapter;
import androidx.recyclerview.widget.RecyclerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.VodItem;
import com.holin.zaixia.util.Thumbs;

/**
 * 在线影视结果列表（作者：Holin）。
 *
 * 一个刻意的设计：演员命中的结果会多一行"主演 …"。
 * 因为搜"周星驰"出来的片名里根本没有这三个字，不标出来用户会以为是搜错了——
 * 这一行就是把"为什么给你这条"解释清楚，比加任何提示文案都有效。
 *
 * 作者：Holin
 */
public class VodAdapter extends ListAdapter<VodItem, VodAdapter.VH> {

    public interface OnAction {
        void onPlay(VodItem item);

        void onCopy(VodItem item);
    }

    private static final int POSTER_W = 216;   // 72dp @3x
    private static final int POSTER_H = 288;   // 96dp @3x

    private final OnAction action;

    public VodAdapter(OnAction action) {
        super(DIFF);
        this.action = action;
    }

    private static final DiffUtil.ItemCallback<VodItem> DIFF = new DiffUtil.ItemCallback<VodItem>() {
        @Override
        public boolean areItemsTheSame(@NonNull VodItem a, @NonNull VodItem b) {
            return a.key().equals(b.key());
        }

        @Override
        public boolean areContentsTheSame(@NonNull VodItem a, @NonNull VodItem b) {
            return a.name.equals(b.name)
                    && a.remarks.equals(b.remarks)
                    && a.year.equals(b.year)
                    && a.play.equals(b.play);
        }
    };

    @NonNull
    @Override
    public VH onCreateViewHolder(@NonNull ViewGroup parent, int viewType) {
        View v = LayoutInflater.from(parent.getContext()).inflate(R.layout.item_vod, parent, false);
        return new VH(v);
    }

    @Override
    public void onBindViewHolder(@NonNull VH h, int position) {
        VodItem it = getItem(position);
        Context ctx = h.itemView.getContext();

        h.name.setText(it.name);
        h.tag.setText(it.source);
        h.remarks.setText(it.remarks);
        h.remarks.setVisibility(it.remarks.isEmpty() ? View.GONE : View.VISIBLE);

        String meta = it.meta();
        h.meta.setText(meta);
        h.meta.setVisibility(meta.isEmpty() ? View.GONE : View.VISIBLE);

        String credit = it.credit();
        if ("credit".equals(it.via) && !credit.isEmpty()) {
            h.credit.setText("主演 " + credit);
            h.credit.setVisibility(View.VISIBLE);
        } else {
            h.credit.setVisibility(View.GONE);
        }

        // 海报首字占位：图没下来时这一格也不是空的。图到了会盖住首字，不需要回调切显隐
        h.posterText.setText(it.name.isEmpty() ? "" : it.name.substring(0, 1));
        Thumbs.load(h.poster, R.id.tag_thumb, it.cover, POSTER_W, POSTER_H);

        h.itemView.setOnClickListener(v -> {
            if (action != null) action.onPlay(it);
        });
        h.itemView.setOnLongClickListener(v -> {
            if (action != null) action.onCopy(it);
            return true;
        });
    }

    static class VH extends RecyclerView.ViewHolder {
        final ImageView poster;
        final TextView posterText;
        final TextView name;
        final TextView meta;
        final TextView tag;
        final TextView remarks;
        final TextView credit;

        VH(@NonNull View v) {
            super(v);
            poster = v.findViewById(R.id.ivPoster);
            posterText = v.findViewById(R.id.tvPosterText);
            name = v.findViewById(R.id.tvName);
            meta = v.findViewById(R.id.tvMeta);
            tag = v.findViewById(R.id.tvTag);
            remarks = v.findViewById(R.id.tvRemarks);
            credit = v.findViewById(R.id.tvCredit);
        }
    }
}
