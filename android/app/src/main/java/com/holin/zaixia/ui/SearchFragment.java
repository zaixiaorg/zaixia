// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​‌​​‌‌​‌‌​​‌​‌​‌‌​​​​‌​‌‌‌​​‌​​‌‌​​​‌‌​‌‌​‌​​​​‌​​​‌‌​​‌‌‌​​‌​​‌‌​​​​‌​‌‌​​‌‌‌​‌‌​‌‌​‌​‌‌​​‌​‌​‌‌​‌‌‌​​‌‌‌​‌​​​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.Editable;
import android.text.TextUtils;
import android.text.TextWatcher;
import android.view.LayoutInflater;
import android.view.View;
import android.view.ViewGroup;
import android.view.inputmethod.EditorInfo;
import android.view.inputmethod.InputMethodManager;
import android.widget.EditText;
import android.widget.HorizontalScrollView;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.core.content.ContextCompat;
import androidx.fragment.app.Fragment;
import androidx.recyclerview.widget.LinearLayoutManager;
import androidx.recyclerview.widget.RecyclerView;

import com.google.android.material.chip.Chip;
import com.google.android.material.chip.ChipGroup;
import com.google.android.material.snackbar.Snackbar;
import com.holin.zaixia.MainActivity;
import com.holin.zaixia.R;
import com.holin.zaixia.core.Core;
import com.holin.zaixia.core.NavApi;
import com.holin.zaixia.core.NavItem;
import com.holin.zaixia.core.SearchApi;
import com.holin.zaixia.core.SearchItem;
import com.holin.zaixia.core.Track;
import com.holin.zaixia.core.VodApi;
import com.holin.zaixia.core.VodItem;
import com.holin.zaixia.player.PlayerActivity;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.Locale;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * 搜索页：一个输入框，两种满足方式。
 *
 * 分段说明（这是这一版的核心改动）：
 *  「磁力下载」拿到的是种子，要先等元数据再等下载，适合想存下来的人；
 *  「在线即看」拿到的是 m3u8，点开就播，适合手机上的"现在就想看"。
 *  两者共用同一个输入框和历史记录，因为用户的意图是一样的——我想看这部片。
 *
 * 移动端取舍（这几点和 PC 网页端刻意不同）：
 *  1. 进页面不自动弹键盘，也不自动发请求——用户先看到热门词和历史，成本更低
 *  2. 只有点「搜索」按钮或按键盘上的搜索键才发请求，不做输入停顿自动搜
 *  3. 输入过程中不动已有结果，改完词再确认，避免输一个字就跳一次列表
 *  4. 磁力卡片整张可点就加入下载，在线卡片整张可点就直接播
 *
 * 作者：Holin
 */
public class SearchFragment extends Fragment implements SearchAdapter.OnAction, VodAdapter.OnAction {

    private static final String SP_NAME = "zx_search";
    private static final String K_HIS = "history";
    /** 热词缓存（服务端 api/hotwords.php 每天一换，本地 6 小时最多刷一次） */
    private static final String K_HOT = "hot_words";
    private static final String K_HOT_TS = "hot_ts";
    /** 热词本地缓存 1 小时：热搜榜一天换几轮，缓存太久就变成"昨天的热门" */
    private static final long HOT_TTL = 60 * 60 * 1000L;
    private static final String HOT_URL = "https://www.zaixia.org/api/hotwords.php?n=12";
    private static final int HIS_MAX = 10;
    private static final int PAGE = 40;
    private static final int VOD_PAGE = 30;
    /** 服务端 search.php 的硬上限（mb_strlen > 60 直接拒）。客户端先拦，省一次白跑。 */
    private static final int MAX_Q = 60;
    /** 直达条标题最多显示几个字，超出省略（内容仍在 title 里） */
    private static final int OUT_TITLE_MAX = 24;

    private static final int MODE_BT = 0;
    private static final int MODE_VOD = 1;
    /**
     * 资源库：不是检索，是一份"后台巡检过还活着"的站点目录。
     * 数据走 /api/nav.php，点卡片交给系统浏览器——本站不代理、不缓存别人的页面。
     */
    private static final int MODE_NAV = 2;

    /**
     * 热词兜底表：只在首次安装、且还没拉过 /api/hotwords.php 时顶一下。
     * 正常情况显示的是服务端按当天热映/热搜筛出来的词（见 loadHotWords）。
     */
    private static final String[] HOT = {
            "流浪地球", "三体", "甄嬛传", "让子弹飞", "狂飙", "繁花", "无间道", "Adobe Photoshop"
    };

    private EditText etQuery;
    private TextView btnClear;
    private TextView btnSearch;
    private TextView tvCount;
    private TextView tvMapped;
    private TextView tvEmptyDesc;
    private TextView tvEmptyTitle;
    private TextView segBt;
    private TextView segVod;
    private TextView segNav;
    private ProgressBar pbLine;
    private RecyclerView list;
    private View guide;
    private View boxEmpty;
    private View boxHistory;
    private View boxOut;
    private LinearLayout chipsOut;
    private TextView tvOutTitle;
    private View root;

    private SearchAdapter adapter;
    private VodAdapter vodAdapter;
    /** 上一次在线即看的结果，用于"同片的其他源"自动回退 */
    private List<VodItem> vodLast = new ArrayList<>();
    private NavAdapter navAdapter;

    /** 资源库全量（拉一次，之后本地过滤） */
    private final List<NavItem> navAll = new ArrayList<>();
    private boolean navLoaded = false;
    private boolean navBusy = false;
    private int navTries = 0;
    private String navErr = "";

    /** 当前模式：磁力 / 在线即看。切模式不清输入框，只换列表和请求目标 */
    private int mode = MODE_BT;

    private final Handler ui = new Handler(Looper.getMainLooper());

    /** 当前真正发出的查询词，重试时复用 */
    private String lastQuery = "";

    @Nullable
    @Override
    public View onCreateView(@NonNull LayoutInflater inflater, @Nullable ViewGroup parent,
                             @Nullable Bundle state) {
        return inflater.inflate(R.layout.fragment_search, parent, false);
    }

    @Override
    public void onViewCreated(@NonNull View v, @Nullable Bundle state) {
        super.onViewCreated(v, state);
        root = v;
        etQuery = v.findViewById(R.id.etQuery);
        btnClear = v.findViewById(R.id.btnClear);
        btnSearch = v.findViewById(R.id.btnSearch);
        tvCount = v.findViewById(R.id.tvCount);
        tvMapped = v.findViewById(R.id.tvMapped);
        tvEmptyDesc = v.findViewById(R.id.tvEmptyDesc);
        tvEmptyTitle = v.findViewById(R.id.tvEmptyTitle);
        pbLine = v.findViewById(R.id.pbLine);
        list = v.findViewById(R.id.list);
        guide = v.findViewById(R.id.guide);
        boxEmpty = v.findViewById(R.id.boxEmpty);
        boxHistory = v.findViewById(R.id.boxHistory);
        boxOut = v.findViewById(R.id.boxOut);
        chipsOut = v.findViewById(R.id.chipsOut);
        tvOutTitle = v.findViewById(R.id.tvOutTitle);
        segBt = v.findViewById(R.id.segBt);
        segVod = v.findViewById(R.id.segVod);
        segNav = v.findViewById(R.id.segNav);

        adapter = new SearchAdapter(this);
        vodAdapter = new VodAdapter(this);
        navAdapter = new NavAdapter(this::openNav);
        list.setLayoutManager(new LinearLayoutManager(getContext()));
        list.setAdapter(adapter);

        segBt.setOnClickListener(x -> switchMode(MODE_BT));
        segVod.setOnClickListener(x -> switchMode(MODE_VOD));
        segNav.setOnClickListener(x -> switchMode(MODE_NAV));

        etQuery.addTextChangedListener(new TextWatcher() {
            @Override
            public void beforeTextChanged(CharSequence s, int a, int b, int c) {
            }

            @Override
            public void onTextChanged(CharSequence s, int a, int b, int c) {
            }

            @Override
            public void afterTextChanged(Editable e) {
                String q = e.toString().trim();
                btnClear.setVisibility(q.isEmpty() ? View.GONE : View.VISIBLE);
                // 资源库模式：输入只在本地过滤目录，一个请求都不发
                if (mode == MODE_NAV) {
                    filterNav(q);
                    return;
                }
                // 只处理"清空"这一种情况：回到引导页并作废在途请求。
                // 其余任何时候都不发请求——输到一半就跳结果是最容易误伤人的地方。
                if (q.isEmpty()) {
                    SearchApi.cancel();
                    VodApi.cancel();
                    showGuide();
                }
            }
        });

        etQuery.setOnEditorActionListener((tv, actionId, ev) -> {
            if (actionId == EditorInfo.IME_ACTION_SEARCH) {
                submitQuery();
                return true;
            }
            return false;
        });

        btnSearch.setOnClickListener(x -> submitQuery());

        btnClear.setOnClickListener(x -> etQuery.setText(""));

        v.findViewById(R.id.btnClearHistory).setOnClickListener(x -> {
            SharedPreferences sp = requireContext().getSharedPreferences(SP_NAME, Context.MODE_PRIVATE);
            sp.edit().remove(K_HIS).apply();
            renderHistory();
        });

        loadHotWords(v.findViewById(R.id.chipsHot));
        renderHistory();
        renderSegment();
        prefetchNav();
    }

    @Override
    public void onDestroyView() {
        super.onDestroyView();
        SearchApi.cancel();
        VodApi.cancel();
        etQuery = null;
        btnClear = null;
        btnSearch = null;
        tvCount = null;
        tvMapped = null;
        tvEmptyDesc = null;
        tvEmptyTitle = null;
        segBt = null;
        segVod = null;
        segNav = null;
        pbLine = null;
        list = null;
        guide = null;
        navAdapter = null;
        boxOut = null;
        chipsOut = null;
        tvOutTitle = null;
        boxEmpty = null;
        boxHistory = null;
        root = null;
    }

    // ------------------------------------------------------------------ 模式

    private void switchMode(int m) {
        if (m == mode) return;
        mode = m;
        renderSegment();

        // 两个接口都在途的请求全部作废，否则切过去还会冒出一批旧模式的结果
        SearchApi.cancel();
        VodApi.cancel();

        if (list != null) {
            if (m == MODE_BT) list.setAdapter(adapter);
            else if (m == MODE_VOD) list.setAdapter(vodAdapter);
            else list.setAdapter(navAdapter);
        }
        tvMapped.setVisibility(View.GONE);
        if (m != MODE_BT && boxOut != null) boxOut.setVisibility(View.GONE);

        if (m == MODE_NAV) {
            // 资源库不打网络检索：有缓存直接铺，没缓存才拉一次目录
            tvCount.setText("");
            boxHistory.setVisibility(View.GONE);
            loadNav();
            return;
        }

        renderHistory();
        String q = etQuery == null ? "" : etQuery.getText().toString().trim();
        if (q.isEmpty()) {
            showGuide();
        } else {
            doSearch(q, false);
        }
    }

    private void renderSegment() {
        if (segBt == null || segVod == null || segNav == null) return;
        Context ctx = requireContext();
        TextView[] all = {segBt, segVod, segNav};
        int[] ids = {MODE_BT, MODE_VOD, MODE_NAV};
        for (int i = 0; i < all.length; i++) {
            boolean on = mode == ids[i];
            all[i].setBackgroundResource(on ? R.drawable.bg_seg_on : 0);
            all[i].setTextColor(ContextCompat.getColor(ctx, on ? R.color.blue : R.color.ink2));
            all[i].setTypeface(null, on ? android.graphics.Typeface.BOLD : android.graphics.Typeface.NORMAL);
        }
    }

    // ------------------------------------------------------------------ 资源库

    /** 拉目录：一次请求，之后切模式都不再打网络 */
    private void loadNav() {
        if (navBusy) return;
        if (navLoaded) {
            filterNav(etQuery == null ? "" : etQuery.getText().toString().trim());
            return;
        }
        navBusy = true;
        tvCount.setText(getString(R.string.nav_loading));
        list.setVisibility(View.GONE);
        guide.setVisibility(View.GONE);
        boxEmpty.setVisibility(View.VISIBLE);
        if (tvEmptyTitle != null) tvEmptyTitle.setText("资源库拉取中");
        tvEmptyDesc.setText(R.string.nav_loading_desc);

        NavApi.load(false, new NavApi.Cb() {
            @Override
            public void onOk(List<NavItem> data) {
                navBusy = false;
                if (getView() == null) return;
                navAll.clear();
                if (data != null) navAll.addAll(data);
                navLoaded = !navAll.isEmpty();
                navErr = "";
                filterNav(etQuery == null ? "" : etQuery.getText().toString().trim());
            }

            @Override
            public void onErr(String msg) {
                navBusy = false;
                if (getView() == null || mode != MODE_NAV) return;
                navErr = msg == null ? "网络异常" : msg;
                tvCount.setText("");
                list.setVisibility(View.GONE);
                boxEmpty.setVisibility(View.VISIBLE);
                if (tvEmptyTitle != null) tvEmptyTitle.setText("资源库没拉下来");
                tvEmptyDesc.setText("资源库拉取失败：" + navErr + "。点「搜索」重试。");
            }
        });
    }

    /** 本地过滤：不联网、不等确认，输一个字就筛一次 */
    private void filterNav(String q) {
        if (mode != MODE_NAV || list == null) return;
        List<NavItem> hit = new ArrayList<>();
        for (NavItem it : navAll) if (it.match(q)) hit.add(it);

        String tail = q.isEmpty() ? "" : " · 过滤「" + q + "」";
        tvCount.setText(String.format(Locale.US, "%d 个站点%s", hit.size(), tail));
        tvMapped.setVisibility(View.GONE);
        guide.setVisibility(View.GONE);

        if (hit.isEmpty()) {
            list.setVisibility(View.GONE);
            boxEmpty.setVisibility(View.VISIBLE);
            if (tvEmptyTitle != null) {
                tvEmptyTitle.setText(navAll.isEmpty() ? "资源库还没拉到" : "资源库里没有匹配");
            }
            tvEmptyDesc.setText(navAll.isEmpty()
                    ? getString(R.string.nav_loading_desc)
                    : "目录里没有匹配「" + q + "」的站点。清空输入框看全部，或换磁力下载去搜资源。");
            return;
        }
        boxEmpty.setVisibility(View.GONE);
        list.setVisibility(View.VISIBLE);
        navAdapter.submit(hit);
        list.scrollToPosition(0);
    }

    /** 点资源库卡片：在本 App 的站内窗口打开，带上了当前搜索词就去自动填 */
    private void openNav(NavItem it) {
        if (it == null || getView() == null) return;
        String q = etQuery == null ? "" : etQuery.getText().toString().trim();
        if (q.isEmpty()) q = lastQuery;
        if (it.canSearch() && !TextUtils.isEmpty(q)) {
            LibWebActivity.open(requireContext(), it.searchUrl(q), it.name, q, false);
        } else {
            LibWebActivity.open(requireContext(), it.url, it.name, q, !TextUtils.isEmpty(q));
        }
        if (!TextUtils.isEmpty(q)) {
            pushHistory(q);
            renderHistory();
        }
    }

    /** 统一的外部打开口子：ACTION_VIEW + 兜底提示 */
    private void openExternal(String url, String name) {
        if (url == null || url.isEmpty() || getView() == null) return;
        try {
            Intent i = new Intent(Intent.ACTION_VIEW, Uri.parse(url));
            i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            requireContext().startActivity(i);
            if (name != null && !name.trim().isEmpty()) {
                pushHistory(name);
                renderHistory();
            }
        } catch (Exception e) {
            Toast.makeText(requireContext(), "没有可用的浏览器打开这个地址", Toast.LENGTH_SHORT).show();
        }
    }

    // ------------------------------------------------------------------ 站外直达

    /**
     * 静默预取目录：磁力下载搜完就能立刻给出「站外直达」，
     * 不必等用户先点一次资源库。失败就安静地不显示，不打断主流程。
     */
    private void prefetchNav() {
        if (navLoaded || navBusy) return;
        // 服务端异常时别在每次搜索后重复拉一次目录：最多自动试两回，之后交给用户手动点资源库
        if (navTries >= 2) return;
        navTries++;
        navBusy = true;
        NavApi.load(false, new NavApi.Cb() {
            @Override
            public void onOk(List<NavItem> data) {
                navBusy = false;
                navAll.clear();
                if (data != null) navAll.addAll(data);
                navLoaded = !navAll.isEmpty();
                if (getView() == null) return;
                if (mode == MODE_NAV) {
                    filterNav(etQuery == null ? "" : etQuery.getText().toString().trim());
                } else if (mode == MODE_BT) {
                    String q = etQuery == null ? "" : etQuery.getText().toString().trim();
                    if (q.isEmpty()) q = lastQuery;
                    renderOut(q);
                }
            }

            @Override
            public void onErr(String msg) {
                navBusy = false;
            }
        });
    }

    /** 结果上方那条「站外直达」：只用带 {q} 模板、能直达到结果页的站 */
    private void renderOut(String q) {
        if (boxOut == null || chipsOut == null) return;
        if (mode != MODE_BT || TextUtils.isEmpty(q)) {
            boxOut.setVisibility(View.GONE);
            return;
        }
        List<NavItem> rows = new ArrayList<>();
        for (NavItem it : navAll) if (it.canSearch()) rows.add(it);
        if (rows.isEmpty()) {
            boxOut.setVisibility(View.GONE);
            prefetchNav();
            return;
        }
        chipsOut.removeAllViews();
        int max = Math.min(rows.size(), 12);
        for (int i = 0; i < max; i++) chipsOut.addView(makeOutChip(rows.get(i), q));
        if (tvOutTitle != null) {
            // 长词不能把标题撑成三行，把内容挤下去。标题只做标识，真要看清就看输入框。
            String show = q;
            if (q.codePointCount(0, q.length()) > OUT_TITLE_MAX) {
                // 按码位截断，避免把 emoji / 生僻字劈成半个
                show = q.substring(0, q.offsetByCodePoints(0, OUT_TITLE_MAX)) + "…";
            }
            tvOutTitle.setText("去站外搜「" + show + "」");
            tvOutTitle.setContentDescription("去站外搜「" + q + "」");
        }
        boxOut.setVisibility(View.VISIBLE);
    }

    private TextView makeOutChip(NavItem it, String q) {
        Context ctx = requireContext();
        TextView c = new TextView(ctx);
        c.setText(it.name);
        c.setTextSize(12f);
        c.setTextColor(ContextCompat.getColor(ctx, R.color.ink2));
        c.setBackgroundResource(R.drawable.bg_nav_chip);
        c.setPadding((int) dp(11), (int) dp(7), (int) dp(11), (int) dp(7));
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT);
        lp.rightMargin = (int) dp(7);
        c.setLayoutParams(lp);
        c.setClickable(true);
        c.setFocusable(true);
        c.setOnClickListener(v -> {
            boolean hasTmpl = it.canSearch();
            LibWebActivity.open(requireContext(), hasTmpl ? it.searchUrl(q) : it.url, it.name, q, !hasTmpl);
            pushHistory(q);
            renderHistory();
        });
        return c;
    }

    // ------------------------------------------------------------------ 渲染

    private void renderChips(ChipGroup group, List<String> words) {
        if (group == null) return;
        group.removeAllViews();
        for (String w : words) group.addView(makeChip(w));
    }

    /**
     * 热词改由服务端每天换：api/hotwords.php 会从豆瓣热映/热剧 + 微博热搜里筛作品名，
     * 客户端只做三件事——有缓存先画（秒开）、后台 6 小时内最多刷一次、拉不到就退回内置词。
     * 原来是写死 8 个词，用一周就和"当下热门"脱节了。
     */
    private void loadHotWords(final ChipGroup group) {
        if (group == null || getContext() == null) return;
        SharedPreferences sp = requireContext().getSharedPreferences(SP_NAME, Context.MODE_PRIVATE);
        List<String> cached = splitWords(sp.getString(K_HOT, ""));
        renderChips(group, cached.isEmpty() ? Arrays.asList(HOT) : cached);

        long ts = sp.getLong(K_HOT_TS, 0L);
        if (System.currentTimeMillis() - ts < HOT_TTL) return;

        new Thread(() -> {
            List<String> got = parseHotWords(httpGet(HOT_URL));
            if (got.isEmpty() || getContext() == null) return;
            sp.edit().putString(K_HOT, TextUtils.join("|", got))
                    .putLong(K_HOT_TS, System.currentTimeMillis()).apply();
            runOnUi(() -> {
                if (!isAdded() || getView() == null) return;
                ChipGroup g = getView().findViewById(R.id.chipsHot);
                renderChips(g, got);
            });
        }, "hot-words").start();
    }

    private void runOnUi(Runnable r) {
        if (getActivity() != null) getActivity().runOnUiThread(r);
    }

    private static List<String> splitWords(String raw) {
        List<String> out = new ArrayList<>();
        if (TextUtils.isEmpty(raw)) return out;
        for (String s : raw.split("\\|")) {
            String t = s.trim();
            if (!t.isEmpty() && !out.contains(t)) out.add(t);
        }
        return out;
    }

    private static List<String> parseHotWords(String body) {
        List<String> out = new ArrayList<>();
        if (TextUtils.isEmpty(body)) return out;
        try {
            JSONObject j = new JSONObject(body);
            JSONArray arr = j.optJSONArray("words");
            if (arr == null) return out;
            for (int i = 0; i < arr.length() && out.size() < 12; i++) {
                String w = arr.optString(i, "").trim();
                if (!w.isEmpty() && !out.contains(w)) out.add(w);
            }
        } catch (Exception ignore) {
        }
        return out;
    }

    private static String httpGet(String url) {
        HttpURLConnection c = null;
        try {
            c = (HttpURLConnection) new URL(url).openConnection();
            c.setConnectTimeout(4000);
            c.setReadTimeout(6000);
            c.setRequestProperty("Accept", "application/json");
            c.setRequestProperty("User-Agent", "Zaixia-Android");
            if (c.getResponseCode() != 200) return null;
            InputStream in = c.getInputStream();
            ByteArrayOutputStream bo = new ByteArrayOutputStream();
            byte[] buf = new byte[4096];
            int n;
            while ((n = in.read(buf)) > 0) bo.write(buf, 0, n);
            in.close();
            return new String(bo.toByteArray(), StandardCharsets.UTF_8);
        } catch (Exception e) {
            return null;
        } finally {
            if (c != null) c.disconnect();
        }
    }

    private void renderHistory() {
        if (boxHistory == null || getView() == null) return;
        List<String> his = history();
        boxHistory.setVisibility(his.isEmpty() ? View.GONE : View.VISIBLE);
        ChipGroup g = getView().findViewById(R.id.chipsHistory);
        renderChips(g, his);
    }

    private Chip makeChip(String text) {
        Context ctx = requireContext();
        Chip c = new Chip(ctx);
        c.setText(text);
        c.setTextSize(12f);
        c.setCheckable(false);
        c.setClickable(true);
        c.setEnsureMinTouchTargetSize(false);
        c.setChipMinHeight(dp(32));
        c.setChipCornerRadius(dp(16));
        c.setChipBackgroundColorResource(R.color.surface);
        c.setChipStrokeWidth(dp(1));
        c.setChipStrokeColorResource(R.color.line);
        c.setTextColor(ContextCompat.getColor(ctx, R.color.ink2));
        c.setChipIconVisible(false);
        c.setOnClickListener(x -> doSearch(text, true));
        return c;
    }

    private void showGuide() {
        if (guide == null) return;
        guide.setVisibility(View.VISIBLE);
        list.setVisibility(View.GONE);
        boxEmpty.setVisibility(View.GONE);
        tvMapped.setVisibility(View.GONE);
        if (boxOut != null) boxOut.setVisibility(View.GONE);
        tvCount.setText("");
        submitEmpty();
    }

    private void submitEmpty() {
        if (mode == MODE_BT) adapter.submitList(new ArrayList<>());
        else if (mode == MODE_VOD) vodAdapter.submitList(new ArrayList<>());
    }

    private void showLoading(boolean on) {
        if (pbLine == null) return;
        pbLine.setVisibility(on ? View.VISIBLE : View.GONE);
        if (on) {
            boxEmpty.setVisibility(View.GONE);
            guide.setVisibility(View.GONE);
            tvMapped.setVisibility(View.GONE);
        }
    }

    // ------------------------------------------------------------------ 搜索

    /** 唯一的搜索入口：搜索按钮和键盘搜索键都走这里 */
    private void submitQuery() {
        String q = etQuery == null ? "" : etQuery.getText().toString().trim();

        // 资源库：按钮=按当前词过滤；目录没拉到过=重试拉取。都不联网检索
        if (mode == MODE_NAV) {
            hideKeyboard();
            if (!navLoaded || !navErr.isEmpty()) {
                navLoaded = false;
                loadNav();
            } else {
                filterNav(q);
            }
            return;
        }

        if (q.isEmpty()) {
            // 空着点搜索时，把焦点和键盘交回输入框，比弹一句提示更顺手
            etQuery.requestFocus();
            InputMethodManager imm = (InputMethodManager) requireContext()
                    .getSystemService(Context.INPUT_METHOD_SERVICE);
            if (imm != null) imm.showSoftInput(etQuery, InputMethodManager.SHOW_IMPLICIT);
            return;
        }
        doSearch(q, true);
    }

    private void doSearch(String raw, boolean immediate) {
        String q = raw == null ? "" : raw.trim();
        if (mode == MODE_NAV) {
            filterNav(q);
            return;
        }
        if (q.isEmpty()) {
            showGuide();
            return;
        }
        if (immediate) {
            etQuery.setText(q);
            hideKeyboard();
        }

        // 服务端聚合源只收 60 字（实测 60 收、61 拒）。超了就不打这一枪：
        // 之前是等它返回再弹一句"关键词过长"的 Snackbar，3 秒后消失、结果区还被清成首屏引导，
        // 用户只看到"搜了一下什么都没有"。现在本地就拦下，把原因和出口（站外直达）摆着不动。
        if (mode == MODE_BT && q.codePointCount(0, q.length()) > MAX_Q) {
            lastQuery = q;
            Track.search(q);
            renderTooLong(q);
            return;
        }

        // 发新请求前统一作废在途请求，避免旧词的结果盖掉新词
        SearchApi.cancel();
        VodApi.cancel();

        lastQuery = q;
        showLoading(true);
        tvCount.setText(getString(mode == MODE_BT ? R.string.search_checking : R.string.vod_checking));

        // 只记搜索词本身，不记点击了哪一条
        Track.search(q);

        if (mode == MODE_BT) searchBt(q);
        else searchVod(q);
    }

    private void searchBt(String q) {
        SearchApi.search(q, PAGE, new SearchApi.Cb() {
            @Override
            public void onOk(SearchApi.Result r) {
                if (getView() == null || mode != MODE_BT) return;
                showLoading(false);
                renderResult(q, r);
            }

            @Override
            public void onErr(String msg) {
                if (getView() == null || mode != MODE_BT) return;
                showLoading(false);
                // 服务端也会因为超长拒（本地按码位数拦，服务端按字符数算，边界可能对不齐），
                // 这种情况走同一套"太长"界面，不要退回首屏引导
                if (msg != null && (msg.contains("过长") || msg.contains("太长") || msg.contains("too long"))) {
                    renderTooLong(q);
                    return;
                }
                tvCount.setText("");
                showGuide();
                Snackbar.make(root, msg, Snackbar.LENGTH_LONG)
                        .setAction(R.string.search_retry, x -> doSearch(lastQuery, false))
                        .show();
            }
        });
    }

    private void searchVod(String q) {
        VodApi.search(q, VOD_PAGE, new VodApi.Cb() {
            @Override
            public void onOk(VodApi.Result r) {
                if (getView() == null || mode != MODE_VOD) return;
                showLoading(false);
                renderVodResult(r);
            }

            @Override
            public void onErr(String msg) {
                if (getView() == null || mode != MODE_VOD) return;
                showLoading(false);
                tvCount.setText("");
                showGuide();
                Snackbar.make(root, msg, Snackbar.LENGTH_LONG)
                        .setAction(R.string.search_retry, x -> doSearch(lastQuery, false))
                        .show();
            }
        });
    }

    /**
     * 关键词超过 60 字：不联网，直接把原因和出口摆出来。
     * 重点是直达条必须留着——长词恰恰是最需要"换个站去搜"的场景，
     * 以前这里退回首屏引导，等于把唯一的出口也收走了。
     */
    private void renderTooLong(String q) {
        if (getView() == null) return;
        showLoading(false);
        tvMapped.setVisibility(View.GONE);
        list.setVisibility(View.GONE);
        guide.setVisibility(View.GONE);
        boxEmpty.setVisibility(View.VISIBLE);
        if (tvEmptyTitle != null) tvEmptyTitle.setText("关键词太长");

        renderOut(q);
        boolean outShown = boxOut != null && boxOut.getVisibility() == View.VISIBLE;
        int n = q.codePointCount(0, q.length());
        String head = "本站聚合源只收 " + MAX_Q + " 字以内，这个词有 " + n + " 个字。";
        tvEmptyDesc.setText(head + (outShown
                ? "站外直达不限长度，直接点上面任意一个站去搜。"
                : "把它压到 " + MAX_Q + " 字以内再搜一次，或切到资源库自己挑站。"));

        if (outShown) {
            // 只有直达条真出来了才不再弹提示，避免两层同样的话叠在一起
            return;
        }
        Snackbar.make(root, "关键词太长，本站只收 " + MAX_Q + " 字以内", Snackbar.LENGTH_LONG).show();
    }

    private void renderResult(String q, SearchApi.Result r) {
        boolean hasTrans = !r.translated.isEmpty();
        String mapped = hasTrans ? TextUtils.join(" / ", r.translated) : "";

        tvCount.setText(String.format(Locale.US, "%d 个结果 · %.1fs%s",
                r.total, r.elapsed, r.cached ? " · 缓存" : ""));

        if (hasTrans) {
            tvMapped.setVisibility(View.VISIBLE);
            tvMapped.setText("已映射 " + q + " → " + mapped);
        } else {
            tvMapped.setVisibility(View.GONE);
        }

        if (r.items.isEmpty()) {
            list.setVisibility(View.GONE);
            guide.setVisibility(View.GONE);
            boxEmpty.setVisibility(View.VISIBLE);
            if (tvEmptyTitle != null) tvEmptyTitle.setText(R.string.search_empty_title);
            renderOut(q);
            // 直达条真出现了才让用户"点上面"，否则指着一个不存在的东西说话
            boolean outShown = boxOut != null && boxOut.getVisibility() == View.VISIBLE;
            String head = hasTrans ? "按「" + mapped + "」检索没有结果" : "本站聚合源没有匹配的资源";
            tvEmptyDesc.setText(head + (outShown
                    ? "。换个关键词，或者点上面的站外直达去别的站找。"
                    : "。换个关键词再试，或切到资源库自己挑站。"));
            return;
        }

        pushHistory(q);
        renderHistory();

        boxEmpty.setVisibility(View.GONE);
        guide.setVisibility(View.GONE);
        list.setVisibility(View.VISIBLE);
        adapter.submitList(r.items);
        list.scrollToPosition(0);
        renderOut(q);
    }

    private void renderVodResult(VodApi.Result r) {        // 源在线数直接写在这里：片子搜不到时，用户能自己判断是"片库没有"还是"源挂了"
        if (boxOut != null) boxOut.setVisibility(View.GONE);
        String count = String.format(Locale.US, "%d 个结果 · %.1fs", r.total, r.elapsed);
        if (r.srcAll > 0) count += " · " + getString(R.string.vod_sources, r.srcOk, r.srcAll);
        tvCount.setText(count);
        tvMapped.setVisibility(View.GONE);

        if (r.items.isEmpty()) {
            list.setVisibility(View.GONE);
            guide.setVisibility(View.GONE);
            boxEmpty.setVisibility(View.VISIBLE);
            if (tvEmptyTitle != null) tvEmptyTitle.setText(R.string.search_empty_title);
            tvEmptyDesc.setText(getString(R.string.vod_empty_desc));
            return;
        }

        pushHistory(lastQuery);
        renderHistory();

        boxEmpty.setVisibility(View.GONE);
        guide.setVisibility(View.GONE);
        list.setVisibility(View.VISIBLE);
        vodLast = r.items;
        vodAdapter.submitList(r.items);
        list.scrollToPosition(0);
    }

    // ------------------------------------------------------------------ 交互

    @Override
    public void onPick(SearchItem item) {
        if (item == null || getView() == null) return;
        final Context app = requireContext().getApplicationContext();
        final View anchor = root;

        final Snackbar wait = Snackbar.make(anchor, "正在加入下载…", Snackbar.LENGTH_INDEFINITE);
        wait.show();

        new Thread(() -> {
            String err = null;
            try {
                if (!Core.get().ensure(app)) throw new IllegalStateException("下载内核未就绪");
                Core.get().addTask(item.magnet);
            } catch (Exception e) {
                err = e.getMessage() == null ? e.getClass().getSimpleName() : e.getMessage();
            }
            final String errF = err;
            ui.post(() -> {
                if (getView() == null) return;
                wait.dismiss();
                if (errF == null) {
                    Snackbar.make(anchor, R.string.search_added, Snackbar.LENGTH_LONG)
                            .setAction(R.string.search_view, x -> goDownload())
                            .show();
                } else {
                    Snackbar.make(anchor, "加入失败：" + errF, Snackbar.LENGTH_LONG).show();
                }
            });
        }, "zaixia-take").start();
    }

    @Override
    public void onCopy(SearchItem item) {
        if (item == null || getView() == null) return;
        ClipboardManager cm = (ClipboardManager) requireContext().getSystemService(Context.CLIPBOARD_SERVICE);
        if (cm != null) {
            cm.setPrimaryClip(ClipData.newPlainText("magnet", item.magnet));
            Toast.makeText(requireContext(), R.string.search_copy_done, Toast.LENGTH_SHORT).show();
        }
    }

    /** 在线卡片：整张可点直接进播放页，不再多一次"选清晰度"的跳转 */
    @Override
    public void onPlay(VodItem item) {
        if (item == null || getView() == null || item.play.isEmpty()) return;
        // 带上海报，这样它进了"最近观看"之后是有图的，不是一个光秃秃的字
        PlayerActivity.start(requireContext(), item.play, item.name, true, item.cover, 0, altSources(item));
    }

    /**
     * 同一部片在别的采集站上的地址，按列表顺序（源在线数高的在前）。
     * 采集站的链被撤是常态，一个 404 就让整次点击失败太亏，带上去让播放页自己回退。
     */
    private String[] altSources(VodItem cur) {
        if (cur == null || vodLast == null || vodLast.isEmpty()) return null;
        String key = cur.name == null ? "" : cur.name.trim();
        if (key.isEmpty()) return null;
        List<String> out = new ArrayList<>();
        for (VodItem it : vodLast) {
            if (it == null || it.play == null || it.play.isEmpty()) continue;
            if (it.play.equals(cur.play)) continue;
            if (!key.equals(it.name == null ? "" : it.name.trim())) continue;
            if (!out.contains(it.play)) out.add(it.play);
            if (out.size() >= 6) break;
        }
        return out.isEmpty() ? null : out.toArray(new String[0]);
    }

    @Override
    public void onCopy(VodItem item) {        if (item == null || getView() == null) return;
        ClipboardManager cm = (ClipboardManager) requireContext().getSystemService(Context.CLIPBOARD_SERVICE);
        if (cm != null) {
            cm.setPrimaryClip(ClipData.newPlainText("m3u8", item.play));
            Toast.makeText(requireContext(), R.string.vod_copy_done, Toast.LENGTH_SHORT).show();
        }
    }

    private void goDownload() {
        if (getActivity() instanceof MainActivity) {
            ((MainActivity) getActivity()).goDownload();
        }
    }

    // ------------------------------------------------------------------ 辅助

    private List<String> history() {
        List<String> out = new ArrayList<>();
        if (!isAdded()) return out;
        SharedPreferences sp = requireContext().getSharedPreferences(SP_NAME, Context.MODE_PRIVATE);
        String raw = sp.getString(K_HIS, "");
        if (TextUtils.isEmpty(raw)) return out;
        for (String s : raw.split("\u0001")) {
            if (!s.trim().isEmpty()) out.add(s);
        }
        return out;
    }

    private void pushHistory(String q) {
        if (!isAdded() || q == null || q.trim().isEmpty()) return;
        List<String> list0 = history();
        list0.remove(q);
        list0.add(0, q);
        while (list0.size() > HIS_MAX) list0.remove(list0.size() - 1);
        SharedPreferences sp = requireContext().getSharedPreferences(SP_NAME, Context.MODE_PRIVATE);
        sp.edit().putString(K_HIS, TextUtils.join("\u0001", list0)).apply();
    }

    private void hideKeyboard() {
        View v = getView();
        if (v == null || getContext() == null) return;
        InputMethodManager imm = (InputMethodManager) getContext().getSystemService(Context.INPUT_METHOD_SERVICE);
        if (imm != null) imm.hideSoftInputFromWindow(v.getWindowToken(), 0);
    }

    private float dp(float v) {
        return v * (getResources() == null ? 1f : getResources().getDisplayMetrics().density);
    }
}
