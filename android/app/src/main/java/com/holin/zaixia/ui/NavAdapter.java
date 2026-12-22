// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​​‌‌‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌​​​​​‌​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​‌​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.widget.TextView;

import androidx.annotation.NonNull;
import androidx.recyclerview.widget.RecyclerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.NavItem;

import java.util.ArrayList;
import java.util.List;

/**
 * 资源库卡片列表。
 *
 * 只负责画，不管打开浏览器——点击交给 Fragment，因为 Fragment 手里有 Context 和埋点。
 *
 * 作者：Holin
 */
public class NavAdapter extends RecyclerView.Adapter<NavAdapter.VH> {

    public interface OnOpen {
        void onOpen(NavItem it);
    }

    private final List<NavItem> data = new ArrayList<>();
    private final OnOpen onOpen;

    public NavAdapter(OnOpen onOpen) {
        this.onOpen = onOpen;
    }

    public void submit(List<NavItem> rows) {
        data.clear();
        if (rows != null) data.addAll(rows);
        notifyDataSetChanged();
    }

    public int count() {
        return data.size();
    }

    @NonNull
    @Override
    public VH onCreateViewHolder(@NonNull ViewGroup parent, int viewType) {
        View v = LayoutInflater.from(parent.getContext()).inflate(R.layout.item_nav, parent, false);
        return new VH(v);
    }

    @Override
    public void onBindViewHolder(@NonNull VH h, int pos) {
        NavItem it = data.get(pos);
        h.tvIco.setText(it.initial());
        h.tvName.setText(it.name);
        h.tvTag.setText(it.tagCn());
        String des = it.des == null ? "" : it.des.trim();
        h.tvDes.setText(des);
        h.tvDes.setVisibility(des.isEmpty() ? View.GONE : View.VISIBLE);
        h.tvHost.setText((it.cat == null || it.cat.isEmpty() ? "" : it.cat + " · ") + it.host());
        h.itemView.setOnClickListener(v -> {
            if (onOpen != null) onOpen.onOpen(it);
        });
    }

    @Override
    public int getItemCount() {
        return data.size();
    }

    static class VH extends RecyclerView.ViewHolder {
        final TextView tvIco;
        final TextView tvName;
        final TextView tvTag;
        final TextView tvDes;
        final TextView tvHost;

        VH(View v) {
            super(v);
            tvIco = v.findViewById(R.id.tvIco);
            tvName = v.findViewById(R.id.tvName);
            tvTag = v.findViewById(R.id.tvTag);
            tvDes = v.findViewById(R.id.tvDes);
            tvHost = v.findViewById(R.id.tvHost);
        }
    }
}
