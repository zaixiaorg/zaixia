# 著作权声明与举证指引

**权利人**：Holin
**作品名称**：「在下 Zaixia」多协议下载器
**作品范围**：Go 下载内核（`core/`、`win7/core/`）、Windows 桌面壳（`desktop/`、`win7/desktop/`）、Android 客户端（`android/`）、浏览器扩展（`extension/`）、官网与内容管理系统（`site/`）
**首次公开发表**：2026-12-22（本仓库首次提交 `5879008`）
**授权协议**：GPL-3.0-or-later（全文见 `LICENSE`）

---

## 一、权利主张

本仓库中除第三方依赖（Go modules、NuGet 包、Gradle 依赖、前端开源库）之外的全部源代码、界面设计、文档与素材，均由 Holin 独立创作完成，依法享有著作权。

署名以三种方式同时固化，任一方式被单独删除都不影响其余两者继续作为证据。

---

## 二、三重可验证凭据

### 凭据 1 · 可见署名（SPDX 标准）

全部 107 个源文件（`.go` 38 / `.cs` 11 / `.java` 29 / `.php` 29）文件头均含标准版权标识：

```
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
```

批量核验命令：

```bash
grep -rl "SPDX-FileCopyrightText: 2026 Holin" .
```

### 凭据 2 · 不可见数字水印

每个源文件头部第 4 行的注释内嵌有一段零宽字符序列，肉眼不可见、在 GitHub 页面与任何编辑器中都不显示，但会随复制粘贴一同被带走。

**编码规则**：`U+200B`（零宽空格）= 二进制 `0`，`U+200C`（零宽非连接符）= 二进制 `1`，`U+200D`（零宽连接符）= 终止符；每 8 个比特还原为一个 ASCII 字符。

**每个文件的水印明文**：`HOLIN|ZAIXIA|2026|<该文件相对路径>`

**提取方法**（怀疑对方代码源自本项目时执行）：

```python
import sys
def extract(path):
    tick = open(path, encoding='utf-8').read()
    bits = ''.join('0' if c == '\u200b' else '1' for c in tick if c in '\u200b\u200c')
    if not bits: return None
    chars = [chr(int(bits[i:i+8], 2)) for i in range(0, len(bits) // 8 * 8, 8)]
    return ''.join(chars)
print(extract(sys.argv[1]))
```

输出形如 `HOLIN|ZAIXIA|2026|core/bulk.go`，其中路径即指向本仓库的具体文件。

### 凭据 3 · 全量指纹清单

`SOURCE-FINGERPRINT.txt` 记录 177 个源文件的 SHA-256 摘要（含文件相对路径），清单自身摘要：

```
5da7aed9e4d04206b0dcc0f5b168d432e4bc0b2e11a9bbd6a8715e76f1b4b1d9
```

该清单与本声明一同提交至 GitHub，**提交时间由 GitHub 服务器记录**，第三方（法院、公证处、鉴定机构）可通过 `https://api.github.com/repos/zaixiaorg/zaixia/commits` 查询不可回溯篡改的时间戳。

---

## 三、侵权比对流程（四步）

1. **哈希比对**：对疑似侵权代码逐个源文件计算 SHA-256，与 `SOURCE-FINGERPRINT.txt` 对照。完全一致即直接命中。
2. **水印提取**：若对方改动过代码导致哈希不符，执行凭据 2 的提取脚本。水印藏在注释里，普通"删除版权声明"操作通常不会清除零宽字符，往往整套代码仍带着原始路径水印。
3. **结构相似度**：水印若被专业工具剥离，比对以下不可轻易改写的创作痕迹：函数签名与参数顺序、私有变量命名习惯、中文错误提示原文、注释措辞、常量魔数、文件内代码段排列顺序。
4. **证据链闭合**：以上任一项命中，配合本文件、`SOURCE-FINGERPRINT.txt` 的 GitHub 提交时间、以及首次公开发表记录，形成完整证据链。

---

## 四、授权范围与商用边界

本项目以 **GPL-3.0-or-later** 发布：

| 使用方式 | 是否允许 | 条件 |
| --- | --- | --- |
| 个人使用、学习、修改 | 允许 | 无附加条件 |
| 企业内部自用 | 允许 | 无附加条件 |
| 分发衍生作品 | 允许 | **必须同样以 GPL-3.0 开源全部衍生代码** |
| 闭源商用（集成进商业产品而不开源） | **不允许** | 需另行取得商业授权 |
| 去除署名后分发 | **不允许** | 违反 GPL-3.0 第 4、5 条 |

**关键提示**：GPL-3.0 并不禁止"收费"，它禁止的是"闭源"。任何把本项目代码集成进闭源商业产品、且不公开源代码的行为，即构成著作权侵权，权利人可直接主张停止侵害与赔偿。

商业授权洽谈：`imholin@foxmail.com`

---

## 五、权利人

Holin · 官网 <https://www.zaixia.org> · 仓库 <https://github.com/zaixiaorg/zaixia>
