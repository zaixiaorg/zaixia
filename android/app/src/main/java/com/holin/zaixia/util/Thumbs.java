// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌​​‌​‌‌​​‌​​​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​​‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌‌‌​‌​​‌‌​​​​‌​‌‌​‌​​‌​‌‌‌‌​​​​‌‌​‌​​‌​‌‌​​​​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌‌​‌​​​‌‌​‌​​‌​‌‌​‌‌​​​​‌​‌‌‌‌​‌​‌​‌​​​‌‌​‌​​​​‌‌‌​‌​‌​‌‌​‌‌​‌​‌‌​​​‌​​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌​‌​‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌​​​​‌‍
package com.holin.zaixia.util;

import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.os.Handler;
import android.os.Looper;
import android.util.LruCache;
import android.widget.ImageView;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.lang.ref.WeakReference;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * 海报加载器（作者：Holin）。
 *
 * 为什么不引入 Glide / Coil：这两个库加进来至少 1.5 MB，而这里只需要
 * "拉一张缩略图、缓存、塞进列表"三件事。96dp 高的图在 3x 屏上也就 288px，
 * 自己降采样反而更快。
 *
 * 两个必须做对的点：
 *  1) 列表复用 —— 图回来时这个 ImageView 可能已经绑了别的片，用 tag 比对丢弃；
 *  2) 降采样 —— 原图动辄 1200×1600，不采样的话列表滑两屏就 OOM。
 *
 * 作者：Holin
 */
public final class Thumbs {

    private static final int CACHE_BYTES = 8 * 1024 * 1024;

    private static final LruCache<String, Bitmap> CACHE = new LruCache<String, Bitmap>(CACHE_BYTES) {
        @Override
        protected int sizeOf(String key, Bitmap v) {
            return v.getByteCount();
        }
    };

    private static final ExecutorService POOL = Executors.newFixedThreadPool(3, r -> {
        Thread t = new Thread(r, "zx-thumb");
        t.setPriority(Thread.MIN_PRIORITY);
        return t;
    });

    private static final Handler UI = new Handler(Looper.getMainLooper());

    private Thumbs() {
    }

    /**
     * @param tagId 用来打标记的 id，通常是 R.id.tag_thumb
     * @param w     目标宽（px），用于计算采样率
     * @param h     目标高（px）
     */
    public static void load(ImageView iv, int tagId, String url, int w, int h) {
        if (iv == null) return;
        iv.setTag(tagId, url);
        iv.setImageDrawable(null);
        if (url == null || url.isEmpty()) return;

        Bitmap hit = CACHE.get(url);
        if (hit != null) {
            iv.setImageBitmap(hit);
            return;
        }

        final WeakReference<ImageView> ref = new WeakReference<>(iv);
        POOL.execute(() -> {
            Bitmap bm = fetch(url, w, h);
            if (bm == null) return;
            CACHE.put(url, bm);
            UI.post(() -> {
                ImageView v = ref.get();
                if (v == null) return;
                if (!url.equals(v.getTag(tagId))) return;   // 已经被复用给别的片了
                v.setImageBitmap(bm);
            });
        });
    }

    private static Bitmap fetch(String url, int reqW, int reqH) {
        HttpURLConnection c = null;
        try {
            c = (HttpURLConnection) new URL(url).openConnection();
            c.setConnectTimeout(6000);
            c.setReadTimeout(10000);
            c.setInstanceFollowRedirects(true);
            c.setRequestProperty("User-Agent", "Zaixia/1.2 (Android)");
            c.setRequestProperty("Accept", "image/*");
            if (c.getResponseCode() != 200) return null;
            byte[] raw = readAll(c.getInputStream());
            if (raw == null || raw.length == 0) return null;

            BitmapFactory.Options o = new BitmapFactory.Options();
            o.inJustDecodeBounds = true;
            BitmapFactory.decodeByteArray(raw, 0, raw.length, o);
            o.inSampleSize = sample(o.outWidth, o.outHeight, reqW, reqH);
            o.inJustDecodeBounds = false;
            o.inPreferredConfig = Bitmap.Config.RGB_565;   // 海报不需要透明通道，省一半内存
            return BitmapFactory.decodeByteArray(raw, 0, raw.length, o);
        } catch (Exception e) {
            return null;
        } finally {
            if (c != null) c.disconnect();
        }
    }

    private static byte[] readAll(InputStream in) throws Exception {
        ByteArrayOutputStream bos = new ByteArrayOutputStream();
        byte[] buf = new byte[8192];
        int n;
        int guard = 0;
        while ((n = in.read(buf)) > 0) {
            bos.write(buf, 0, n);
            // 海报再大也有个上限，超过 6MB 基本就是错链或者被劫持成了别的东西
            if ((guard += n) > 6 * 1024 * 1024) break;
        }
        in.close();
        return bos.toByteArray();
    }

    private static int sample(int w, int h, int reqW, int reqH) {
        int s = 1;
        if (w <= 0 || h <= 0 || reqW <= 0 || reqH <= 0) return s;
        while (w / (s * 2) >= reqW && h / (s * 2) >= reqH) s *= 2;
        return s;
    }
}
