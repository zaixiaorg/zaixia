// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌​​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌​​​​​‌​‌‌​​​‌‌​‌‌‌​‌​​​‌‌​‌​​‌​‌‌‌​‌‌​​‌‌​‌​​‌​‌‌‌​‌​​​‌‌‌‌​​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia;

import android.content.Intent;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.TextUtils;

import androidx.appcompat.app.AlertDialog;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.content.ContextCompat;
import androidx.fragment.app.Fragment;
import androidx.fragment.app.FragmentTransaction;

import com.google.android.material.bottomnavigation.BottomNavigationView;
import com.holin.zaixia.core.CoreService;
import com.holin.zaixia.core.Update;
import com.holin.zaixia.ui.DownloadsFragment;
import com.holin.zaixia.ui.MineFragment;
import com.holin.zaixia.ui.PlayFragment;
import com.holin.zaixia.ui.SearchFragment;

import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * 四个 Tab 的容器：下载 / 搜索 / 即播 / 我的。
 *
 * 用 show/hide 而不是 replace：来回切 Tab 不重建列表，滚动位置和输入框内容都留着，
 * 这是移动端和 PC 端最不一样的地方——用户会疯狂在两个页面之间跳。
 *
 * 作者：Holin
 */
public class MainActivity extends AppCompatActivity {

    private static final int TAB_DOWNLOAD = 0;
    private static final int TAB_SEARCH = 1;
    private static final int TAB_PLAY = 2;
    private static final int TAB_MINE = 3;

    private final List<Fragment> frags = new ArrayList<>(4);
    private BottomNavigationView nav;
    private DownloadsFragment downloads;

    /** 版本检查用单线程，避免和内核启动抢 CPU */
    private final ExecutorService updIo = Executors.newSingleThreadExecutor();
    private final Handler updUi = new Handler(Looper.getMainLooper());
    private boolean updateTipShown = false;
    /** 当前挂着的更新对话框，防止手动连点叠出两个 */
    private AlertDialog updDlg;

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setContentView(R.layout.activity_main);

        downloads = new DownloadsFragment();
        frags.add(downloads);
        frags.add(new SearchFragment());
        frags.add(new PlayFragment());
        frags.add(new MineFragment());

        FragmentTransaction ft = getSupportFragmentManager().beginTransaction();
        for (Fragment f : frags) {
            ft.add(R.id.container, f);
        }
        ft.commitNow();
        show(TAB_DOWNLOAD);

        nav = findViewById(R.id.nav);
        nav.setOnItemSelectedListener(item -> {
            int id = item.getItemId();
            if (id == R.id.tab_download) {
                show(TAB_DOWNLOAD);
                return true;
            }
            if (id == R.id.tab_search) {
                show(TAB_SEARCH);
                return true;
            }
            if (id == R.id.tab_play) {
                show(TAB_PLAY);
                return true;
            }
            if (id == R.id.tab_mine) {
                show(TAB_MINE);
                return true;
            }
            return false;
        });

        // 内核托管到前台服务，熄屏不被回收
        ContextCompat.startForegroundService(this, new Intent(this, CoreService.class));

        // 启动即静默对一次版本，发现新版再弹；同一版本只弹一次，不烦人
        checkUpdateSilently();

        handleIntent(getIntent());
    }

    @Override
    protected void onDestroy() {
        updUi.removeCallbacksAndMessages(null);
        updIo.shutdownNow();
        super.onDestroy();
    }

    // ------------------------------------------------------------ 自动检查更新

    private void checkUpdateSilently() {
        updIo.execute(() -> {
            final Update.Info info = Update.check(this, false);
            updUi.post(() -> promptUpdate(info, false));
        });
    }

    /** 用户手点「检查更新」时调用：忽略节流与去重，必须给出结果反馈 */
    public void manualCheckUpdate() {
        updIo.execute(() -> {
            final Update.Info info = Update.check(this, true);
            updUi.post(() -> {
                if (isFinishing() || isDestroyed()) return;
                if (info == null || !info.reachable) {
                    refreshMineBadge();
                    new AlertDialog.Builder(this)
                            .setTitle("检查失败")
                            .setMessage("连不上版本服务器，请检查网络后重试。\n当前版本 v"
                                    + BuildConfig.VERSION_NAME)
                            .setPositiveButton("知道了", null)
                            .show();
                    return;
                }
                if (!info.hasNew) {
                    refreshMineBadge();
                    new AlertDialog.Builder(this)
                            .setTitle("已是最新版本")
                            .setMessage("当前 v" + BuildConfig.VERSION_NAME
                                    + (info.version.isEmpty() ? "" : "，服务器最新 v" + info.version))
                            .setPositiveButton("好", null)
                            .show();
                    return;
                }
                promptUpdate(info, true);
            });
        });
    }

    /** 「我的」页的更新文字回到真实状态 */
    private void refreshMineBadge() {
        for (Fragment f : frags) {
            if (f instanceof MineFragment && f.isAdded()) {
                ((MineFragment) f).refreshUpdateBadge();
            }
        }
    }

    /**
     * @param manual 用户主动点「检查更新」为 true——此时必须弹，不受「同一版本只提示一次」限制。
     *               上一版把手动入口也套进了自动去重，点下去直接 return，看起来就是没反应。
     */
    private void promptUpdate(Update.Info info, boolean manual) {
        if (info == null || !info.hasNew) return;
        if (isFinishing() || isDestroyed()) return;

        // 自动检查：同一版本只弹一次，别每次冷启动都骚扰
        if (!manual) {
            if (updateTipShown) return;
            if (!info.force && !Update.shouldPrompt(this, info.code)) return;
            updateTipShown = true;
            Update.markPrompted(this, info.code);
        }

        if (updDlg != null && updDlg.isShowing()) updDlg.dismiss();

        StringBuilder msg = new StringBuilder();
        msg.append("v").append(BuildConfig.VERSION_NAME).append("  →  v").append(info.version);
        if (!info.sizeText().isEmpty()) msg.append("（").append(info.sizeText()).append("）");
        msg.append("\n\n");
        if (!info.notes.isEmpty()) msg.append(info.notes).append("\n\n");
        msg.append(info.force
                ? "此版本为必须更新，旧版本已停止服务。"
                : "在 App 内直接下载安装，装完自动覆盖，不用去官网。");

        AlertDialog.Builder b = new AlertDialog.Builder(this)
                .setTitle(info.force ? "必须更新" : "发现新版本")
                .setMessage(msg.toString())
                .setPositiveButton("立即更新", (d, w) -> Update.downloadAndInstall(this, info))
                .setNegativeButton("去官网下载", (d, w) -> Update.openInBrowser(this, info));
        if (!info.force) {
            b.setNeutralButton("稍后", (d, w) -> d.dismiss());
        }
        AlertDialog dlg = b.create();
        dlg.setCancelable(!info.force);
        dlg.setOnDismissListener(d -> {
            if (updDlg == dlg) updDlg = null;
            refreshMineBadge();
        });
        updDlg = dlg;
        dlg.show();
    }

    @Override
    protected void onResume() {
        super.onResume();
        // 刚从「允许安装未知应用」页面回来，接着把包下完，不用用户再点一次
        Update.resumePending(this);
    }

    /** 搜索页加完任务后引导用户去看进度 */
    public void goDownload() {
        if (nav != null) nav.setSelectedItemId(R.id.tab_download);
    }

    private void show(int idx) {
        FragmentTransaction ft = getSupportFragmentManager().beginTransaction();
        for (int i = 0; i < frags.size(); i++) {
            if (i == idx) {
                ft.show(frags.get(i));
            } else {
                ft.hide(frags.get(i));
            }
        }
        ft.commitAllowingStateLoss();
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        handleIntent(intent);
    }

    /** 浏览器点磁力链接、或别的 App 分享文本过来，直接落到下载页并开跑。 */
    private void handleIntent(Intent it) {
        if (it == null) return;
        String link = null;
        String action = it.getAction();
        if (Intent.ACTION_VIEW.equals(action) && it.getData() != null) {
            link = it.getData().toString();
        } else if (Intent.ACTION_SEND.equals(action)) {
            link = it.getStringExtra(Intent.EXTRA_TEXT);
        }
        if (TextUtils.isEmpty(link)) return;

        // 分享正文常常带标题和换行，只取第一条像链接的内容
        String pick = null;
        for (String line : link.split("\n")) {
            String s = line.trim();
            if (s.isEmpty()) continue;
            if (s.startsWith("http://") || s.startsWith("https://")
                    || s.startsWith("magnet:") || s.startsWith("ed2k:")
                    || s.startsWith("thunder:")) {
                pick = s;
                break;
            }
            if (pick == null) pick = s;
        }
        if (TextUtils.isEmpty(pick)) return;

        if (nav != null) nav.setSelectedItemId(R.id.tab_download);
        downloads.fillAndStart(pick);
    }
}
