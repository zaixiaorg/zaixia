package main

// 建任务请求的选项字段容错。
//
// 内核的标准字段是 opts（复数），历史上不少脚本、第三方集成和手写调用按
// opt（单数）传。JSON 解码只认已声明 tag，多出来的键会被静默丢弃：任务照样
// 建出来、接口照样返回成功，但限速、保存路径、文件名、自动分类全部失效。
// 这种"成功但没生效"最难排查，所以在入口处把单数形式改名接管，宁可多一层。

import (
	"bytes"
	"encoding/json"
)

// normalizeTaskOpts 把顶层 opt 改名为 opts。已经有 opts 的请求不动，
// 两个都给时以 opts 为准。
func normalizeTaskOpts(body []byte) []byte {
	if len(body) == 0 || !bytes.Contains(body, []byte(`"opt"`)) {
		return body
	}
	var payload map[string]json.RawMessage
	if err := json.Unmarshal(body, &payload); err != nil {
		return body
	}
	if _, has := payload["opts"]; has {
		return body
	}
	legacy, has := payload["opt"]
	if !has {
		return body
	}
	delete(payload, "opt")
	payload["opts"] = legacy
	out, err := json.Marshal(payload)
	if err != nil {
		return body
	}
	return out
}
