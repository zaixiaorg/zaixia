// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​‌​​‌‌​‌‌​​‌​‌​‌‌​​​​‌​‌‌‌​​‌​​‌‌​​​‌‌​‌‌​‌​​​​‌​​​​​‌​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​‌​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.content.Context;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.TextView;

import androidx.annotation.NonNull;
import androidx.core.content.ContextCompat;
import androidx.recyclerview.widget.DiffUtil;
import androidx.recyclerview.widget.ListAdapter;
import androidx.recyclerview.widget.RecyclerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.SearchItem;

import java.util.Locale;

/**
 * 搜索结果列表。
 *
 * 做种数不是一行灰字，而是按热度上色的色块——移动端扫视列表时，
 * 颜色比数字更快到达大脑，用户不需要读具体数值就知道哪个能下得动。
 *
 * 作者：Holin
 */
public class SearchAdapter extends ListAdapter<SearchItem, SearchAdapter.VH> {

    public interface OnAction {
        /** 点卡片：直接加入下载 */
        void onPick(SearchItem item);

        /** 长按：复制磁力链接 */
        void onCopy(SearchItem item);
    }

    private final OnAction action;

    public SearchAdapter(OnAction action) {
        super(DIFF);
        this.action = action;
    }

    private static final DiffUtil.ItemCallback<SearchItem> DIFF =
            new DiffUtil.ItemCallback<SearchItem>() {
                @Override
                public boolean areItemsTheSame(@NonNull SearchItem a, @NonNull SearchItem b) {
                    return a.hash.equals(b.hash);
                }

                @Override
                public boolean areContentsTheSame(@NonNull SearchItem a, @NonNull SearchItem b) {
                    return a.seeders == b.seeders && a.name.equals(b.name) && a.size == b.size;
                }
            };

    @NonNull
    @Override
    public VH onCreateViewHolder(@NonNull ViewGroup parent, int viewType) {
        View v = LayoutInflater.from(parent.getContext()).inflate(R.layout.item_search, parent, false);
        return new VH(v);
    }

    @Override
    public void onBindViewHolder(@NonNull VH h, int position) {
        SearchItem it = getItem(position);
        Context ctx = h.itemView.getContext();

        h.name.setText(it.displayName());

        // 做种色块：绿=充足，橙=可用，蓝=刚够，灰=基本没戏
        h.seed.setText(it.seeders + " 做种");
        int color;
        switch (it.heat()) {
            case 3:
                color = R.color.ok;
                break;
            case 2:
                color = R.color.orange_deep;
                break;
            case 1:
                color = R.color.blue;
                break;
            default:
                color = R.color.ink3;
                break;
        }
        h.seed.setTextColor(ContextCompat.getColor(ctx, color));

        // 元信息只放体积/文件数/来源，做种数已在色块里，不再重复占位
        StringBuilder meta = new StringBuilder();
        if (it.size > 0) meta.append(it.sizeText());
        if (it.files > 1) {
            if (meta.length() > 0) meta.append(" · ");
            meta.append(it.files).append(" 个文件");
        }
        if (it.source != null && it.source.length() > 0) {
            if (meta.length() > 0) meta.append(" · ");
            meta.append(it.source.toUpperCase(Locale.ROOT));
        }
        h.meta.setText(meta.toString());

        h.itemView.setOnClickListener(v -> {
            if (action != null) action.onPick(it);
        });
        h.itemView.setOnLongClickListener(v -> {
            if (action != null) action.onCopy(it);
            return true;
        });
    }

    static class VH extends RecyclerView.ViewHolder {
        final TextView name;
        final TextView seed;
        final TextView meta;

        VH(@NonNull View v) {
            super(v);
            name = v.findViewById(R.id.tvName);
            seed = v.findViewById(R.id.tvSeed);
            meta = v.findViewById(R.id.tvMeta);
        }
    }
}
