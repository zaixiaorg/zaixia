// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​​​​​‌‌​‌‌​​​‌‌​​​​‌​‌‌‌‌​​‌​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌‌​‌​‌​​​​​‌‌​‌‌​​​‌‌​​​​‌​‌‌‌‌​​‌​‌‌​​‌​‌​‌‌‌​​‌​​‌​​​​​‌​‌‌​​​‌‌​‌‌‌​‌​​​‌‌​‌​​‌​‌‌‌​‌‌​​‌‌​‌​​‌​‌‌‌​‌​​​‌‌‌‌​​‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.player;

import android.annotation.SuppressLint;
import android.app.PictureInPictureParams;
import android.content.Context;
import android.content.Intent;
import android.content.pm.ActivityInfo;
import android.content.res.Configuration;
import android.media.AudioManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.util.Rational;
import android.view.MotionEvent;
import android.view.View;
import android.view.WindowManager;
import android.widget.TextView;
import android.widget.Toast;

import androidx.annotation.NonNull;
import androidx.appcompat.app.AppCompatActivity;
import androidx.media3.common.MediaItem;
import androidx.media3.common.PlaybackException;
import androidx.media3.common.util.UnstableApi;
import androidx.media3.datasource.DataSource;
import androidx.media3.datasource.DefaultHttpDataSource;
import androidx.media3.exoplayer.ExoPlayer;
import androidx.media3.exoplayer.source.DefaultMediaSourceFactory;
import androidx.media3.ui.PlayerView;

import com.holin.zaixia.R;
import com.holin.zaixia.core.Track;
import com.holin.zaixia.core.WatchLog;

import java.util.Locale;

/**
 * 播放页：直接吃内核的 /fs/tasks 流式端点。
 *
 * 三个体验点是这一版的重点：
 * 1) 不等下完 —— 内核对未落盘区域会阻塞等待，拖进度条就优先拉那一段；
 * 2) 手势 —— 双击暂停、左右滑跳转、左半屏上下调亮度、右半屏调音量；
 * 3) 画中画 —— 返回到桌面自动缩窗，边看边刷别的。
 *
 * 作者：Holin
 */
@UnstableApi
public class PlayerActivity extends AppCompatActivity {

    private static final String EXTRA_URL = "url";
    private static final String EXTRA_NAME = "name";
    /** true=在线 m3u8（走采集站），false=本地内核的 BT 流。两者失败原因完全不同，提示不能共用 */
    private static final String EXTRA_ONLINE = "online";
    private static final String EXTRA_COVER = "cover";
    /** 从"最近观看"进来时带的上次进度，单位为毫秒 */
    private static final String EXTRA_POS = "pos";
    /** 同一部片的其他源地址。采集站的链经常被撤（404/403），一条挂了自动换下一条 */
    private static final String EXTRA_ALTS = "alts";

    /** 一整屏宽度对应 60 秒，手感比线性映射到全时长更稳。 */
    private static final long SEEK_SPAN_MS = 60_000;
    private static final int TOUCH_SLOP = 18;

    private PlayerView view;
    private ExoPlayer player;
    private TextView tvTip, tvTitle, btnRotate;
    private View errPanel;
    private TextView tvErrTitle, tvErrDesc;
    /** 换源/加载超时的兜底面板，以及"多久没画面就提示"的计时器 */
    private final android.os.Handler ui = new android.os.Handler(android.os.Looper.getMainLooper());
    private Runnable slowHint;
    private boolean everPlayed;

    private float downX, downY;
    private long downAt;
    private long lastTapAt;
    private boolean decided;
    private int mode; // 0 未定 1 跳转 2 亮度 3 音量
    private long seekBase, seekTarget;
    private float brightBase;
    private int volBase;
    private boolean online;
    private String playUrl, playTitle, playCover;
    private long startPos;
    /** 同片的备选源；altIdx 指向当前用的是第几条 */
    private String[] alts;
    private int altIdx = -1;

    public static void start(Context ctx, String url, String name) {
        start(ctx, url, name, false);
    }

    public static void start(Context ctx, String url, String name, boolean online) {
        start(ctx, url, name, online, null, 0);
    }

    /**
     * @param cover 海报地址，可为空（只用于"最近观看"里出图）
     * @param pos   上次看到哪（毫秒），0 表示从头播
     */
    public static void start(Context ctx, String url, String name, boolean online,
                             String cover, long pos) {
        start(ctx, url, name, online, cover, pos, null);
    }

    /**
     * @param alts 同一部片的其他源，按顺序自动回退；null 表示没有备选
     */
    public static void start(Context ctx, String url, String name, boolean online,
                             String cover, long pos, String[] alts) {
        Intent i = new Intent(ctx, PlayerActivity.class);
        i.putExtra(EXTRA_URL, url);
        i.putExtra(EXTRA_NAME, name);
        i.putExtra(EXTRA_ONLINE, online);
        i.putExtra(EXTRA_COVER, cover);
        i.putExtra(EXTRA_POS, pos);
        if (alts != null && alts.length > 0) i.putExtra(EXTRA_ALTS, alts);
        ctx.startActivity(i);
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        setContentView(R.layout.activity_player);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);

        view = findViewById(R.id.player);
        tvTip = findViewById(R.id.tvTip);
        tvTitle = findViewById(R.id.tvTitle);
        errPanel = findViewById(R.id.errPanel);
        tvErrTitle = findViewById(R.id.tvErrTitle);
        tvErrDesc = findViewById(R.id.tvErrDesc);

        String url = getIntent().getStringExtra(EXTRA_URL);
        String name = getIntent().getStringExtra(EXTRA_NAME);
        online = getIntent().getBooleanExtra(EXTRA_ONLINE, false);
        playUrl = url;
        playTitle = name == null ? "" : name;
        playCover = getIntent().getStringExtra(EXTRA_COVER);
        startPos = getIntent().getLongExtra(EXTRA_POS, 0);
        alts = getIntent().getStringArrayExtra(EXTRA_ALTS);
        tvTitle.setText(playTitle);

        // 播放标题用于统计"大家在即播里看什么"，不含链接与进度
        Track.play(playTitle);

        if (url == null || url.isEmpty()) {
            Toast.makeText(this, "没有播放地址", Toast.LENGTH_SHORT).show();
            finish();
            return;
        }

        player = buildPlayer();
        view.setPlayer(player);
        player.setMediaItem(MediaItem.fromUri(Uri.parse(url)));
        player.setPlayWhenReady(true);
        player.prepare();
        // 从"最近观看"接着看：小于 4 秒就不折腾了，直接从头播，
        // 否则会先闪一下黑帧再跳，看着像卡了一下
        if (startPos > 4000) player.seekTo(startPos);
        saveWatch();

        player.addListener(new androidx.media3.common.Player.Listener() {
            @Override
            public void onPlaybackStateChanged(int state) {
                if (state == androidx.media3.common.Player.STATE_READY) {
                    everPlayed = true;
                    cancelSlowHint();
                    hideTip();
                    hideErr();
                } else if (state == androidx.media3.common.Player.STATE_BUFFERING) {
                    armSlowHint();
                }
            }

            @Override
            public void onPlayerError(@NonNull PlaybackException error) {
                // 采集站的链常年被撤：一条 404/403 就自动换同片的下一个源，别让用户自己退回列表挑
                if (online && alts != null && altIdx + 1 < alts.length) {
                    altIdx++;
                    String next = alts[altIdx];
                    // 用常驻提示而不是 Toast：换源要几秒，Toast 一闪而过用户根本看不到发生了什么
                    showTip("第 " + (altIdx + 1) + " 个源打不开，正在换第 " + (altIdx + 2) + " 个…");
                    player.setMediaItem(MediaItem.fromUri(Uri.parse(next)));
                    player.prepare();
                    player.setPlayWhenReady(true);
                    armSlowHint();
                    return;
                }
                // 到这里说明没源可换了：必须给可见的出口，绝不能停在纯黑屏
                showErr(deadReason(error));
            }
        });

        findViewById(R.id.btnBack).setOnClickListener(v -> finish());
        btnRotate = findViewById(R.id.btnRotate);
        btnRotate.setOnClickListener(v -> toggleRotate());
        findViewById(R.id.btnErrBack).setOnClickListener(v -> finish());
        findViewById(R.id.btnErrRetry).setOnClickListener(v -> {
            hideErr();
            hideTip();
            if (player == null) return;
            player.setMediaItem(MediaItem.fromUri(Uri.parse(playUrl)));
            player.prepare();
            player.setPlayWhenReady(true);
            armSlowHint();
        });
        bindGestures();
        applyImmersive();
        armSlowHint();
    }

    // ------------------------------------------------------- 兜底提示/面板

    private void showTip(String s) {
        if (tvTip == null) return;
        tvTip.setText(s);
        tvTip.setVisibility(View.VISIBLE);
    }

    private void hideTip() {
        if (tvTip != null) tvTip.setVisibility(View.GONE);
    }

    /** 所有源都废了，或者长时间连不上：给标题+原因+两个按钮 */
    private void showErr(String reason) {
        cancelSlowHint();
        hideTip();
        if (errPanel == null) return;
        tvErrTitle.setText(online ? "这个片暂时打不开" : "播放失败");
        tvErrDesc.setText(reason);
        errPanel.setVisibility(View.VISIBLE);
    }

    /**
     * 全源失败时的文案。
     * 这里不能再抄 friendly() 那句"回列表换一个源"——列表里已经没源可换了，
     * 说这话等于把用户推回去撞第二堵墙。网络错和片源错要分开说。
     */
    private String deadReason(PlaybackException e) {
        int code = e.errorCode;
        boolean net = code == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_TIMEOUT
                || code == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_FAILED;
        if (!online) {
            return net ? "连不上下载内核。确认任务还在跑，或者回「我的」看内核状态。"
                    : "这个文件暂时打不开。索引可能还在下，等下完再试。";
        }
        if (net) {
            return "网络连不上。检查一下手机网络，然后点「重新加载」。";
        }
        int n = alts == null ? 1 : alts.length + 1;
        String head = n <= 1 ? "这个源连不上了。" : "这部片的 " + n + " 个源都连不上了。";
        return head + "\n\n"
                + "采集站的播放地址经常被撤链，属于对方撤片，不是你的网络问题。"
                + "可以先点「重新加载」，或者返回列表挑别的源；想稳一点就用「磁力下载」自己下一份。";
    }

    private void hideErr() {
        if (errPanel != null) errPanel.setVisibility(View.GONE);
    }

    /** 15 秒还没见画面：先提示"在连源"，别让用户以为卡死；真的失败会走 onPlayerError */
    private void armSlowHint() {
        if (everPlayed) return;
        cancelSlowHint();
        slowHint = () -> {
            if (isFinishing() || player == null) return;
            if (player.getPlaybackState() == androidx.media3.common.Player.STATE_READY) return;
            showTip(online ? "还在连源…采集站慢的时候要等十几秒" : "还在连内核…任务刚起头会慢一点");
        };
        ui.postDelayed(slowHint, 15_000);
    }

    private void cancelSlowHint() {
        if (slowHint != null) {
            ui.removeCallbacks(slowHint);
            slowHint = null;
        }
    }

    /**
     * 横竖屏切换。
     * 为什么不用系统的自动旋转：很多人的手机把「自动旋转」关掉了，视频永远是竖屏，
     * 横过来看大片就只有中间一条。这里是主动向系统请求方向，跟传感器开关无关。
     */
    private void toggleRotate() {
        if (isLandscape()) {
            setRequestedOrientation(ActivityInfo.SCREEN_ORIENTATION_PORTRAIT);
        } else {
            // SENSOR_LANDSCAPE：左倒右倒都行，比 LANDSCAPE 更符合直觉
            setRequestedOrientation(ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE);
        }
        // 旋转动画约 250ms，等它转完再改系统栏，不然会闪一下
        btnRotate.postDelayed(this::applyImmersive, 300);
    }

    private boolean isLandscape() {
        return getResources().getConfiguration().orientation == Configuration.ORIENTATION_LANDSCAPE;
    }

    /** 横屏时全屏沉浸，画面顶到边；竖屏恢复系统栏 */
    private void applyImmersive() {
        if (btnRotate == null) return;
        View d = getWindow().getDecorView();
        if (isLandscape()) {
            d.setSystemUiVisibility(View.SYSTEM_UI_FLAG_FULLSCREEN
                    | View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                    | View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                    | View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY);
            btnRotate.setText("⤡");
        } else {
            d.setSystemUiVisibility(View.SYSTEM_UI_FLAG_VISIBLE);
            btnRotate.setText("⤢");
        }
    }

    @Override
    public void onConfigurationChanged(@NonNull android.content.res.Configuration cfg) {
        super.onConfigurationChanged(cfg);
        applyImmersive();
    }

    private ExoPlayer buildPlayer() {
        // 本地内核是 HTTP，读超时必须给足：BT 边下边播时某一段要等内核去拉，
        // 默认 8 秒会直接判死，这是上一版最容易被骂的地方。
        DefaultHttpDataSource.Factory http = new DefaultHttpDataSource.Factory()
                .setAllowCrossProtocolRedirects(true)
                .setConnectTimeoutMs(15_000)
                .setReadTimeoutMs(60_000)
                .setUserAgent("Zaixia/1.1 (Android)");
        DataSource.Factory factory = http;

        return new ExoPlayer.Builder(this)
                .setMediaSourceFactory(new DefaultMediaSourceFactory(factory))
                .setSeekBackIncrementMs(10_000)
                .setSeekForwardIncrementMs(10_000)
                .build();
    }

    private String friendly(PlaybackException e) {
        int code = e.errorCode;

        // 在线片源：失败几乎都是采集站那边的问题，提示必须指向"换个源"，而不是让用户去重启内核
        if (online) {
            if (code == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_TIMEOUT
                    || code == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_FAILED) {
                return "这个源连不上，回列表换一个源再试";
            }
            if (code == PlaybackException.ERROR_CODE_IO_BAD_HTTP_STATUS) {
                return "片源地址已失效（采集站撤链），回列表换一个源";
            }
            if (code == PlaybackException.ERROR_CODE_PARSING_CONTAINER_UNSUPPORTED
                    || code == PlaybackException.ERROR_CODE_PARSING_CONTAINER_MALFORMED) {
                return "片源格式不兼容，回列表换一个源";
            }
            return "播放失败，回列表换一个源试试";
        }

        if (code == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_TIMEOUT
                || code == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_FAILED) {
            return "连不上内核，确认任务还在下载";
        }
        if (code == PlaybackException.ERROR_CODE_IO_UNSPECIFIED
                || code == PlaybackException.ERROR_CODE_PARSING_CONTAINER_MALFORMED) {
            return "这个文件的索引在尾部，要等下完才能播";
        }
        if (code == PlaybackException.ERROR_CODE_DECODING_FORMAT_UNSUPPORTED
                || code == PlaybackException.ERROR_CODE_PARSING_CONTAINER_UNSUPPORTED) {
            return "解码器不支持这个格式";
        }
        return "播放失败，可以换个文件试试";
    }

    // ---------------------------------------------------------------- 手势

    @SuppressLint("ClickableViewAccessibility")
    private void bindGestures() {
        view.setOnTouchListener((v, e) -> {
            switch (e.getActionMasked()) {
                case MotionEvent.ACTION_DOWN:
                    downX = e.getX();
                    downY = e.getY();
                    downAt = System.currentTimeMillis();
                    decided = false;
                    mode = 0;
                    seekBase = player == null ? 0 : player.getCurrentPosition();
                    seekTarget = seekBase;
                    brightBase = currentBrightness();
                    volBase = audioManager().getStreamVolume(AudioManager.STREAM_MUSIC);
                    return false;

                case MotionEvent.ACTION_MOVE:
                    float dx = e.getX() - downX;
                    float dy = e.getY() - downY;

                    if (!decided && (Math.abs(dx) > TOUCH_SLOP || Math.abs(dy) > TOUCH_SLOP)) {
                        decided = true;
                        if (Math.abs(dx) > Math.abs(dy)) {
                            mode = 1;
                        } else {
                            mode = e.getX() < v.getWidth() / 2f ? 2 : 3;
                        }
                    }
                    if (!decided) return false;

                    if (mode == 1) {
                        long dur = player == null ? 0 : player.getDuration();
                        long delta = (long) (dx / Math.max(1f, v.getWidth()) * SEEK_SPAN_MS);
                        long target = seekBase + delta;
                        if (dur > 0) target = Math.max(0, Math.min(dur, target));
                        else target = Math.max(0, target);
                        seekTarget = target;
                        tip("跳到 " + fmt(target) + (dur > 0 ? " / " + fmt(dur) : ""));
                        return true;
                    }
                    if (mode == 2) {
                        float nb = clamp01(brightBase + dy / (float) v.getHeight());
                        setBrightness(nb);
                        tip("亮度 " + Math.round(nb * 100) + "%");
                        return true;
                    }
                    if (mode == 3) {
                        int max = audioManager().getStreamMaxVolume(AudioManager.STREAM_MUSIC);
                        int nv = volBase + Math.round(-dy / (float) v.getHeight() * max);
                        nv = Math.max(0, Math.min(max, nv));
                        audioManager().setStreamVolume(AudioManager.STREAM_MUSIC, nv, 0);
                        tip("音量 " + Math.round(nv * 100f / Math.max(1, max)) + "%");
                        return true;
                    }
                    return false;

                case MotionEvent.ACTION_UP:
                    if (decided) {
                        if (mode == 1 && player != null) {
                            player.seekTo(seekTarget);
                        }
                        hideTipSoon();
                        return true;
                    }
                    // 没拖动 → 判点击还是双击
                    long now = System.currentTimeMillis();
                    if (now - lastTapAt < 280 && now - downAt < 280) {
                        lastTapAt = 0;
                        togglePlay();
                        return true;
                    }
                    lastTapAt = now;
                    return false;

                default:
                    return false;
            }
        });
    }

    private void togglePlay() {
        if (player == null) return;
        if (player.isPlaying()) {
            player.pause();
            tip("已暂停");
        } else {
            player.play();
            tip("继续播放");
        }
    }

    private void tip(String s) {
        if (tvTip == null) return;
        tvTip.setText(s);
        tvTip.setVisibility(View.VISIBLE);
        tvTip.removeCallbacks(hideTip);
        tvTip.postDelayed(hideTip, 900);
    }

    private void hideTipSoon() {
        if (tvTip != null) tvTip.postDelayed(hideTip, 400);
    }

    private final Runnable hideTip = () -> {
        if (tvTip != null) tvTip.setVisibility(View.GONE);
    };

    private AudioManager audioManager() {
        return (AudioManager) getSystemService(AUDIO_SERVICE);
    }

    private float currentBrightness() {
        WindowManager.LayoutParams lp = getWindow().getAttributes();
        return lp.screenBrightness < 0 ? 0.5f : lp.screenBrightness;
    }

    private void setBrightness(float v) {
        WindowManager.LayoutParams lp = getWindow().getAttributes();
        lp.screenBrightness = v;
        getWindow().setAttributes(lp);
    }

    private static float clamp01(float v) {
        return v < 0 ? 0 : Math.min(v, 1f);
    }

    private static String fmt(long ms) {
        long total = Math.max(0, ms) / 1000;
        long h = total / 3600;
        long m = (total % 3600) / 60;
        long s = total % 60;
        if (h > 0) return String.format(Locale.US, "%d:%02d:%02d", h, m, s);
        return String.format(Locale.US, "%02d:%02d", m, s);
    }

    // ------------------------------------------------------------- 画中画

    @Override
    protected void onUserLeaveHint() {
        super.onUserLeaveHint();
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && player != null && player.isPlaying()) {
            enterPip();
        }
    }

    @SuppressLint("NewApi")
    private void enterPip() {
        try {
            PictureInPictureParams.Builder b = new PictureInPictureParams.Builder();
            b.setAspectRatio(new Rational(16, 9));
            enterPictureInPictureMode(b.build());
        } catch (Exception ignored) {
        }
    }

    @Override
    public void onPictureInPictureModeChanged(boolean inPip, @NonNull android.content.res.Configuration cfg) {
        super.onPictureInPictureModeChanged(inPip, cfg);
        int vis = inPip ? View.GONE : View.VISIBLE;
        findViewById(R.id.btnBack).setVisibility(vis);
        tvTitle.setVisibility(vis);
        if (inPip) tvTip.setVisibility(View.GONE);
    }

    // ------------------------------------------------------------- 生命周期

    @Override
    protected void onPause() {
        super.onPause();
        // 退到后台、切走、锁屏都算"离开"，先把进度落盘，不能等 onDestroy——
        // 系统回收进程时 onDestroy 不一定被叫到
        saveWatch();
        // 进画中画时要继续播，其余情况暂停省电
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.N || !isInPictureInPictureMode()) {
            if (player != null && !isFinishing()) player.pause();
        }
    }

    @Override
    protected void onDestroy() {
        cancelSlowHint();
        saveWatch();
        if (player != null) {
            player.release();
            player = null;
        }
        super.onDestroy();
    }

    /**
     * 把当前进度写进"最近观看"。
     *
     * 几个刻意的取舍：
     * 1) 时长拿不到（HLS 索引还没解析完、直播流）记 0，界面就显示"看了 03:21"，
     *    而不是显示一个假的百分比。
     * 2) 位置取 max(入口进度, 当前进度)，防止"点进去又被拉回 0"把上次进度冲掉。
     * 3) 播放器已释放时直接返回，避免在 onDestroy 之后取位置抛异常。
     */
    private void saveWatch() {
        // 只记在线片源。本地 BT 的播放地址是内核在每次启动时现生成的，
        // 存下来重启后必然打不开，留着只是一条点不动的死链；
        // 本地文件本来就在「可播文件」里实时列着，不需要第二份记录。
        if (!online) return;
        if (player == null || playUrl == null || playUrl.isEmpty()) return;
        try {
            long now = 0;
            long dur = 0;
            try {
                now = player.getCurrentPosition();
                dur = player.getDuration();
            } catch (Exception ignored) {
            }
            if (dur <= 0) dur = 0;

            WatchLog.Item it = new WatchLog.Item();
            it.title = playTitle;
            it.url = playUrl;
            it.cover = playCover == null ? "" : playCover;
            it.source = online ? "在线" : "本地";
            it.pos = Math.max(startPos, now);
            it.dur = dur;
            it.at = System.currentTimeMillis();
            it.online = online;
            // 把还没用过的备选源一起存下来：下次从"最近观看"接着看，
            // 这条地址要是也没了，播放页还能自己换源，不用再搜一遍
            if (alts != null && altIdx + 1 < alts.length) {
                String[] rest = new String[alts.length - altIdx - 1];
                System.arraycopy(alts, altIdx + 1, rest, 0, rest.length);
                it.alts = rest;
            }
            WatchLog.put(this, it);
        } catch (Exception ignored) {
        }
    }
}
