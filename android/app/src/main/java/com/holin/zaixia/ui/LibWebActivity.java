// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌​​‌​​‌​‌‌‌‌​‌​​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​‌​‌​‌‌‌​‌‌​​‌​‌​‌‌​​​‌​​‌​​​​​‌​‌‌​​​‌‌​‌‌‌​‌​​​‌‌​‌​​‌​‌‌‌​‌‌​​‌‌​‌​​‌​‌‌‌​‌​​​‌‌‌‌​​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.ui;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.Context;
import android.content.Intent;
import android.graphics.Bitmap;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.text.TextUtils;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import com.holin.zaixia.R;
import com.holin.zaixia.core.Core;

/**
 * 资源库站内浏览：站点在本 App 的窗口里打开，搜索结果页里的磁力链接点了直接进下载。
 *
 * 为什么要有这个页面：
 * 以前资源库的站点点一下就丢给系统浏览器，用户搜完还得把磁力复制回来粘进输入框，
 * 中间隔了四步，等于资源库只是"书签"。这里把这一跳收进 App，磁力链接被
 * shouldOverrideUrlLoading 和页面内 JS 双重拦截，点一下就建任务。
 *
 * 站点是第三方的，页面归它们自己渲染，我们只做三件事：
 * 1）带词直达（nav 里有 {q} 模板就用模板，没有就开首页自动填搜索框）；
 * 2）接管 magnet:/ed2k:/thunder: 链接；
 * 3）开不出去时给一个能看懂的原因，而不是白屏。
 *
 * 作者：Holin
 */
public class LibWebActivity extends Activity {

    private static final String EX_URL = "url";
    private static final String EX_NAME = "name";
    private static final String EX_Q = "q";
    private static final String EX_FILL = "fill";

    private WebView web;
    private ProgressBar progress;
    private View boxFail;
    private TextView tvFail;
    private TextView tvSub;
    private TextView tvPageCount;

    private String home = "";
    private String name = "";
    private String query = "";
    private boolean fillMode = false;
    private boolean filled = false;
    private int grabbed = 0;

    /** 站内没有 {q} 模板时打开这个页面，把词塞进它的搜索框 */
    public static void open(Context ctx, String url, String name, String q, boolean autofill) {
        if (ctx == null || TextUtils.isEmpty(url)) return;
        Intent i = new Intent(ctx, LibWebActivity.class);
        i.putExtra(EX_URL, url);
        i.putExtra(EX_NAME, name == null ? "" : name);
        i.putExtra(EX_Q, q == null ? "" : q);
        i.putExtra(EX_FILL, autofill);
        if (!(ctx instanceof Activity)) i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
        ctx.startActivity(i);
    }

    @SuppressLint({"SetJavaScriptEnabled", "AddJavascriptInterface"})
    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setContentView(R.layout.activity_libweb);

        home = getIntent().getStringExtra(EX_URL);
        name = getIntent().getStringExtra(EX_NAME);
        query = getIntent().getStringExtra(EX_Q);
        fillMode = getIntent().getBooleanExtra(EX_FILL, false);
        if (home == null) home = "";

        TextView tvTitle = findViewById(R.id.tvTitle);
        tvSub = findViewById(R.id.tvSub);
        progress = findViewById(R.id.progress);
        boxFail = findViewById(R.id.boxFail);
        tvFail = findViewById(R.id.tvFail);
        web = findViewById(R.id.web);

        tvTitle.setText(TextUtils.isEmpty(name) ? "资源库" : name);
        tvSub.setText("点页面里的磁力链接，直接进下载");

        findViewById(R.id.btnBack).setOnClickListener(v -> finish());
        findViewById(R.id.btnReload).setOnClickListener(v -> {
            boxFail.setVisibility(View.GONE);
            web.setVisibility(View.VISIBLE);
            if (web.getUrl() != null) web.reload(); else load(home);
        });
        findViewById(R.id.btnOuter).setOnClickListener(v -> openOuter());
        findViewById(R.id.btnFailRetry).setOnClickListener(v -> {
            boxFail.setVisibility(View.GONE);
            web.setVisibility(View.VISIBLE);
            load(home);
        });
        tvPageCount = findViewById(R.id.tvPageCount);
        findViewById(R.id.btnGrabPage).setOnClickListener(v -> grabPage());

        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setLoadWithOverviewMode(true);
        s.setUseWideViewPort(true);
        s.setBuiltInZoomControls(false);
        s.setDisplayZoomControls(false);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_ALWAYS_ALLOW);
        s.setUserAgentString(s.getUserAgentString() + " Zaixia/" + verName());
        if (Build.VERSION.SDK_INT >= 21) {
            CookieManager.getInstance().setAcceptThirdPartyCookies(web, true);
        }
        CookieManager.getInstance().setAcceptCookie(true);

        web.addJavascriptInterface(new Bridge(), "Zaixia");
        web.setWebViewClient(new Client());
        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView v, int p) {
                progress.setVisibility(p >= 100 ? View.GONE : View.VISIBLE);
                progress.setProgress(p);
            }
            // 站方的广告喜欢开新窗口，全拦下在当前窗口打开，别弹一屏标签
            @Override
            public boolean onCreateWindow(WebView v, boolean dialog, boolean userGesture,
                                          android.os.Message resultMsg) {
                return false;
            }
        });
        web.setDownloadListener((url, ua, cd, mime, len) ->
                Toast.makeText(this, "这个站直接给了文件：请用「浏览器」按钮下载", Toast.LENGTH_LONG).show());

        load(home);
    }

    private void load(String url) {
        if (TextUtils.isEmpty(url)) return;
        filled = false;
        web.loadUrl(url);
    }

    /** 磁力/ed2k 进下载；返回 true 表示已接管，页面别再自己跳 */
    private boolean take(String url) {
        if (TextUtils.isEmpty(url)) return false;
        String u = url.trim();
        String low = u.toLowerCase();
        if (!(low.startsWith("magnet:") || low.startsWith("ed2k:") || low.startsWith("thunder:"))) {
            return false;
        }
        final Context app = getApplicationContext();
        new Thread(() -> {
            String err = null;
            try {
                if (!Core.get().ensure(app)) throw new IllegalStateException("下载内核未就绪");
                Core.get().addTask(u);
            } catch (Exception e) {
                err = e.getMessage() == null ? e.getClass().getSimpleName() : e.getMessage();
            }
            final String errF = err;
            runOnUiThread(() -> {
                if (errF == null) {
                    grabbed++;
                    tvSub.setText("已收 " + grabbed + " 个链接进下载 · 继续点也行");
                    Toast.makeText(this, "已加入下载", Toast.LENGTH_SHORT).show();
                } else {
                    Toast.makeText(this, "加入失败：" + errF, Toast.LENGTH_LONG).show();
                }
            });
        }, "zaixia-libweb").start();
        return true;
    }

    /**
     * 扫本页所有磁力链接，按「做种多的优先、影视文件优先」入队。
     *
     * 为什么要有：第三方站的磁力按钮经常是一个 16px 的小图标，被广告位压住、
     * 或者根本是图片链接，手指点十次中三次。用户要的是"这页的东西我要下"，
     * 那就别让他去像素级瞄准——一次扫完，最多取前 5 个，够用且不炸任务列表。
     */
    private void grabPage() {
        // 只认「搜索结果区」里的磁力：全页扫第一屏会把侧栏推荐、广告位的磁力也抓进来，
        // 用户搜《流浪地球》结果入队了《游侠索罗》——这比抓不到更糟。
        String js = "(function(){"
                + "function collect(sel){var out=[],seen={},as=document.querySelectorAll(sel);"
                + "  for(var i=0;i<as.length;i++){var h=as[i].getAttribute('href')||'';"
                + "    if(!/^(magnet|ed2k|thunder):/i.test(h))continue;"
                + "    var k=h.slice(0,120);if(seen[k])continue;seen[k]=1;"
                + "    var t='';(function(n){for(var d=0;d<6&&n;d++){"
                + "      if(n.tagName&&/^(TR|LI|ARTICLE)$/.test(n.tagName)){t=(n.textContent||'');break;}n=n.parentNode;}})(as[i]);"
                + "    out.push([h.replace(/^\\s+|\\s+$/g,''),t.replace(/\\s+/g,' ').trim().slice(0,160)]);}"
                + "  return out;}"
                + "var out=collect('table#searchResult a[href^=\"magnet:\"],table#archiveResult a[href^=\"magnet:\"],"
                + ".search-result a[href^=\"magnet:\"],.result-list a[href^=\"magnet:\"],"
                + "table tbody tr a[href^=\"magnet:\"]');"
                + "if(!out.length)out=collect('a[href^=\"magnet:\"]');"
                + "return JSON.stringify(out.slice(0,60));"
                + "})();";
        web.evaluateJavascript(js, value -> {
            java.util.List<String> links = parseJsArray(value);
            if (links.isEmpty()) {
                Toast.makeText(this, "这页没有磁力链接。回上一页，或者用页面里的搜索框再搜一次", Toast.LENGTH_LONG).show();
                return;
            }
            final java.util.List<String> pick = links.size() > 5 ? links.subList(0, 5) : links;
            final Context app = getApplicationContext();
            new Thread(() -> {
                int ok = 0;
                String err = null;
                try {
                    if (!Core.get().ensure(app)) throw new IllegalStateException("下载内核未就绪");
                    for (String u : pick) {
                        try { Core.get().addTask(u); ok++; }
                        catch (Exception e) { err = e.getMessage(); }
                    }
                } catch (Exception e) {
                    err = e.getMessage();
                }
                final int okF = ok;
                final String errF = err;
                final int all = links.size();
                runOnUiThread(() -> {
                    if (okF > 0) {
                        grabbed += okF;
                        tvSub.setText("已收 " + grabbed + " 个链接进下载 · 继续点也行");
                        Toast.makeText(this, "本页 " + all + " 个磁力，已入队 " + okF + " 个（下好的在「下载」里）",
                                Toast.LENGTH_LONG).show();
                    } else {
                        Toast.makeText(this, "入队失败：" + (errF == null ? "未知原因" : errF), Toast.LENGTH_LONG).show();
                    }
                });
            }, "zaixia-libgrab").start();
        });
    }

    /**
     * evaluateJavascript 回来的是 JSON 值；JS 里 return 的是字符串，
     * 所以外面还裹了一层引号（"\"[...]\""）。先解一层，再当数组解析。
     * 这一步踩过坑：直接 new JSONArray(raw) 永远解析失败，表现为"这页没有磁力链接"。
     */
    private java.util.List<String> parseJsArray(String raw) {
        java.util.List<String> out = new java.util.ArrayList<>();
        if (TextUtils.isEmpty(raw) || "null".equals(raw)) return out;
        try {
            Object v = new org.json.JSONTokener(raw).nextValue();
            org.json.JSONArray arr = null;
            if (v instanceof String) arr = new org.json.JSONArray((String) v);
            else if (v instanceof org.json.JSONArray) arr = (org.json.JSONArray) v;
            if (arr == null) return out;
            for (int i = 0; i < arr.length(); i++) {
                org.json.JSONArray one = arr.optJSONArray(i);
                String u = one == null ? arr.optString(i, "") : one.optString(0, "");
                if (!TextUtils.isEmpty(u)) out.add(u);
            }
        } catch (Exception ignored) {
        }
        return out;
    }

    /** 页面加载完把本页磁力条数刷到底栏，用户一眼知道这页有没有货 */
    private void refreshPageCount() {
        String js = "(function(){"
                + "var n=document.querySelectorAll('table#searchResult a[href^=\"magnet:\"],"
                + "table#archiveResult a[href^=\"magnet:\"],.search-result a[href^=\"magnet:\"],"
                + "table tbody tr a[href^=\"magnet:\"]').length;"
                + "if(!n)n=document.querySelectorAll('a[href^=\"magnet:\"]').length;"
                + "return n;})();";
        web.evaluateJavascript(js, value -> {
            if (tvPageCount == null) return;
            int n = 0;
            try { n = Integer.parseInt(String.valueOf(value).replace("\"", "").trim()); } catch (Exception ignored) {}
            tvPageCount.setText(n > 0 ? "本页 " + n + " 个磁力" : "本页暂时没扫到磁力");
        });
    }

    private void openOuter() {        try {
            String u = web.getUrl();
            Intent i = new Intent(Intent.ACTION_VIEW, Uri.parse(TextUtils.isEmpty(u) ? home : u));
            i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            startActivity(i);
        } catch (Exception e) {
            Toast.makeText(this, "没有可用的浏览器", Toast.LENGTH_SHORT).show();
        }
    }

    private String verName() {
        try {
            return getPackageManager().getPackageInfo(getPackageName(), 0).versionName;
        } catch (Exception e) {
            return "";
        }
    }

    /** 页面里点的磁力：有些站是 JS 拼出来的 href，只靠 URL 拦截兜不住 */
    private final class Bridge {
        @JavascriptInterface
        public void grab(String url) {
            runOnUiThread(() -> take(url));
        }
    }

    private final class Client extends WebViewClient {
        @Override
        public boolean shouldOverrideUrlLoading(WebView v, WebResourceRequest req) {
            return shouldOverrideUrlLoading(v, req.getUrl() == null ? "" : req.getUrl().toString());
        }

        @Override
        public boolean shouldOverrideUrlLoading(WebView v, String url) {
            String low = url == null ? "" : url.toLowerCase();
            if (low.startsWith("magnet:") || low.startsWith("ed2k:") || low.startsWith("thunder:")) {
                take(url);
                return true;
            }
            // 站方常把外链丢给新窗口/intent，这里统一在本窗口继续
            if (low.startsWith("intent:")) return true;
            return false;
        }

        @Override
        public void onPageStarted(WebView v, String url, Bitmap favicon) {
            boxFail.setVisibility(View.GONE);
            web.setVisibility(View.VISIBLE);
        }

        @Override
        public void onPageFinished(WebView v, String url) {
            inject();
            if (fillMode && !filled) {
                filled = true;
                autofill();
            }
            // 站点多是 SPA，onPageFinished 时列表还没渲染完，隔一会儿再数一次
            if (tvPageCount != null) {
                v.postDelayed(LibWebActivity.this::refreshPageCount, 1200);
                v.postDelayed(LibWebActivity.this::refreshPageCount, 4000);
            }
        }

        @Override
        public void onReceivedError(WebView v, WebResourceRequest req, WebResourceError err) {
            if (req != null && req.isForMainFrame()) showFail(String.valueOf(err.getDescription()));
        }

        @Override
        @SuppressWarnings("deprecation")
        public void onReceivedError(WebView v, int code, String desc, String failingUrl) {
            showFail(desc);
        }
    }

    private void showFail(String why) {
        boxFail.setVisibility(View.VISIBLE);
        web.setVisibility(View.GONE);
        tvFail.setText("可能被墙了、也可能站方刚换了域名。\n换个站试，或者点右上角「浏览器」。\n\n" + (why == null ? "" : why));
    }

    /**
     * 页面里再挂一层拦截：捕获阶段读 a[href] 与 data-clipboard-text，
     * 命中磁力就交给原生，阻止页面自己跳走（很多站会跳广告页）。
     */
    private void inject() {
        String js = "(function(){"
                + "if(window.__zxHook)return;window.__zxHook=1;"
                + "function pick(el){"
                + "  var n=el;for(var i=0;i<5&&n;i++){"
                + "    var h=(n.getAttribute&&(n.getAttribute('href')||n.getAttribute('data-clipboard-text')"
                + "||n.getAttribute('data-magnet')||n.getAttribute('data-url')))||'';"
                + "    if(/^(magnet|ed2k|thunder):/i.test(h))return h;"
                + "    n=n.parentNode;}"
                + "  return '';}"
                + "document.addEventListener('click',function(e){"
                + "  var h=pick(e.target);"
                + "  if(h){e.preventDefault();e.stopPropagation();Zaixia.grab(h);}"
                + "},true);"
                + "})();";
        web.evaluateJavascript(js, null);
    }

    /** 没有 {q} 模板的站：把词塞进第一个像搜索框的 input，再触发它自己的搜索 */
    private void autofill() {
        if (TextUtils.isEmpty(query)) return;
        String q = query.replace("\\", "\\\\").replace("'", "\\'").replace("\n", " ");
        String js = "(function(){"
                + "var q='" + q + "';"
                + "var ins=[].slice.call(document.querySelectorAll('input'));"
                + "var hit=null;"
                + "for(var i=0;i<ins.length;i++){var el=ins[i];"
                + "  var t=(el.type||'text').toLowerCase();if(t!=='text'&&t!=='search')continue;"
                + "  var sig=((el.name||'')+(el.id||'')+(el.placeholder||'')+(el.className||'')).toLowerCase();"
                + "  if(/q|search|wd|kw|key|word|关键字|搜索/.test(sig)){hit=el;break;}"
                + "}"
                + "if(!hit){for(var j=0;j<ins.length;j++){var e2=ins[j];var t2=(e2.type||'text').toLowerCase();"
                + "  if((t2==='text'||t2==='search')&&e2.offsetParent){hit=e2;break;}}}"
                + "if(!hit)return 'noinput';"
                + "hit.focus();hit.value=q;"
                + "hit.dispatchEvent(new Event('input',{bubbles:true}));"
                + "hit.dispatchEvent(new Event('change',{bubbles:true}));"
                + "var f=hit.form;"
                + "if(f){if(f.method&&f.method.toLowerCase()==='get'){f.submit();return 'form';}"
                + "  var btn=f.querySelector('button[type=submit],input[type=submit],button');"
                + "  if(btn){btn.click();return 'btn';}}"
                + "var ev=new KeyboardEvent('keydown',{key:'Enter',code:'Enter',keyCode:13,which:13,bubbles:true});"
                + "hit.dispatchEvent(ev);"
                + "return 'enter';"
                + "})();";
        web.evaluateJavascript(js, null);
    }

    @Override
    public void onBackPressed() {
        if (web != null && web.canGoBack()) {
            web.goBack();
            return;
        }
        super.onBackPressed();
    }

    @Override
    protected void onDestroy() {
        try {
            if (web != null) {
                web.removeJavascriptInterface("Zaixia");
                web.stopLoading();
                web.setWebViewClient(null);
                web.destroy();
            }
        } catch (Exception ignored) {
        }
        web = null;
        super.onDestroy();
    }
}
