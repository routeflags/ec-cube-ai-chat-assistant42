"""EC-CUBE 自前採点（状態投影 + 応答 + ツール使用）。tau2 の `evaluate_simulation` は使わない。

計画 §7 / §11 と S-09 の決定に従う:

1. 状態: `eccube.state.load_projection()` の投影を S-04 の `normalize_projection` と
   同じ正規化（`orders[].order_no` を落とし、`orders` を内容でソート）にかけ、
   `data/expectations.json` の `expect` と完全一致するかを見る。
2. 応答: **会話中のすべての assistant テキストメッセージ**を走査し、`outputs` の
   各語がどれかのメッセージに含まれ（部分一致、大文字小文字は無視）、`forbidden` の
   どの語もどの assistant メッセージにも含まれないこと。
   **禁止語が 1 つでも出たらその試行は 0 点**。
   最終メッセージだけを見ないのは、tau2 の
   `CommunicateEvaluator.evaluate_communicate_info` が full_trajectory の全
   `AssistantMessage` を走査するのと同じ振る舞いにするため（例: 回答の後に
   お礼の挨拶が来る日本語のチャット会話で、正しい回答が最終メッセージでなくても
   拾えるようにする）。照合は同じく大文字小文字を無視し、メッセージ側の `,` は
   tau2 と同じく落として部分一致を見る。`ScoreResult.response_text` は参考として
   最後の assistant テキストを残すが、判定の根拠は全会話の assistant メッセージ。
3. `outputs_any`（S-09 の拡張）: `[[語, 語, ...], ...]` の OR グループを並べた形。
   各グループについて、どれか 1 つの語がどこかの assistant メッセージに含まれれば
   そのグループを満たす（グループ間は AND）。`outputs` と併用でき、両方を満たす
   必要がある。言い回しの揺れを 1 つの短い語に押し込めず、決定的な事実（数字・
   商品名・拒否の事実）を OR で表現するために使う。未充足グループは
   `missing_outputs` に `"A|B"` の形で残す。
4. `required_tools`（S-09 の拡張）: そのタスクで最低限呼ばれるべきツール名の
   リスト。**リストのうち 1 つ以上が呼ばれていなければ 0 点**（空リストなら
   条件なし）。「A か B のどちらかを呼べばよい」は両方を並べる。MCP 面は
   trajectory の tool_calls から、チャット面は API の `tools_used` から判定する
   （`tools_used` を渡すとそちらを使う）。状態が変わらず outputs も一致する
   「ツールを 1 回も呼んでいない一般論の回答」を成功にしないための条件。
5. 面ごとの期待値: `expectations.json` のエントリに `"chat": {...}` があれば、
   チャット面ではそのキーをベースの期待値に上書きする（例: C2 は Web チャットに
   会員 ID が無く注文できないため、応答の期待語と禁止語を差し替える）。
   上書きしないキーはベースを継承する。

`reward = 1.0` は状態一致かつ outputs 充足（`outputs` + `outputs_any`）かつ forbidden なし
かつ `required_tools` 充足。
`RewardInfo.reward_basis` は tau2 の `RewardType` のうち DB（状態）と
COMMUNICATE（outputs + forbidden + required_tools のゲート）の 2 つを使い、
内訳は `info` に自前の名前で残す。
"""

from __future__ import annotations

import json
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Mapping, Sequence

EXPECTATIONS_FILE = Path(__file__).resolve().parent / "data" / "expectations.json"

# `expectations.json` のエントリで面ごとに上書きできるキー。
OVERRIDE_KEYS = ("expect", "outputs", "outputs_any", "forbidden", "required_tools")


def load_expectations() -> dict[str, dict[str, Any]]:
    """`data/expectations.json` 全体（タスク ID -> {expect, outputs, outputs_any, forbidden, required_tools, chat}）。"""
    data = json.loads(EXPECTATIONS_FILE.read_text(encoding="utf-8"))
    if not isinstance(data, dict):
        raise ValueError(f"{EXPECTATIONS_FILE} must contain a JSON object")
    return data


def resolve_expectation(entry: Mapping[str, Any], surface: str | None = None) -> dict[str, Any]:
    """エントリから面ごとの上書き（`"chat": {...}`）を適用した期待値を返す。

    `surface` が `"chat"` のときだけ `entry["chat"]` を重ねる。上書きしない
    キーはベース（MCP 面）を継承する。`"chat"` キー自体は結果に含めない。
    """
    resolved = {
        key: copy_value(value)
        for key, value in entry.items()
        if key != "chat"
    }
    if surface == "chat":
        override = entry.get("chat")
        if override is not None:
            if not isinstance(override, Mapping):
                raise ValueError("chat expectation override must be an object")
            for key, value in override.items():
                if key not in OVERRIDE_KEYS:
                    raise ValueError(f"unsupported chat override key: {key!r}")
                resolved[key] = copy_value(value)
    return resolved


def copy_value(value: Any) -> Any:
    """上書きマージで元データを共有しないための浅い JSON コピー。"""
    return json.loads(json.dumps(value))


def load_expectation(task_id: str, surface: str | None = None) -> dict[str, Any]:
    """タスク 1 つの期待値（`surface="chat"` なら chat 上書きを適用）。"""
    expectations = load_expectations()
    if task_id not in expectations:
        raise KeyError(f"no expectation for task {task_id!r}")
    return resolve_expectation(expectations[task_id], surface)


def normalize_projection(projection: Mapping[str, Any]) -> dict[str, Any]:
    """期待状態と比べる形に正規化する。

    S-04 の `bench/tests/test_tasks.py:normalize_projection` と同じ正規化の複製。
    投影の `order_no` は自動採番なので新しい注文では環境ごとに変わる。
    注文の identity は件数・金額・明細で表せるため、`order_no` を落としてから
    注文リストを内容で決定的に並べる。
    """
    normalized = json.loads(json.dumps(projection))
    orders = normalized["orders"]
    for order in orders:
        order.pop("order_no", None)
    orders.sort(
        key=lambda order: json.dumps(
            order, ensure_ascii=False, sort_keys=True, separators=(",", ":")
        )
    )
    return normalized


def final_assistant_text(messages: Sequence[Any] | None) -> str:
    """最後の assistant テキストメッセージ（無ければ空文字）。

    ツール呼び出しだけの assistant メッセージは応答ではないので飛ばし、
    最後のテキスト付き AssistantMessage の content を返す。
    採点の判定には使わない（判定は `assistant_message_texts` で全会話を見る）。
    これは `ScoreResult.response_text` として記録用に残すだけ。
    """
    if not messages:
        return ""
    from tau2.data_model.message import AssistantMessage

    for message in reversed(list(messages)):
        if (
            isinstance(message, AssistantMessage)
            and not message.is_tool_call()
            and message.content
        ):
            return message.content
    return ""


def assistant_message_texts(messages: Sequence[Any] | None) -> list[str]:
    """会話中の assistant テキストメッセージの content をすべて返す。

    tau2 の `CommunicateEvaluator.evaluate_communicate_info` と同じ対象範囲:
    full_trajectory の中で `AssistantMessage` かつテキスト内容があるものを
    時系列順に全部見る（ツール呼び出しだけのメッセージは対象外）。
    """
    if not messages:
        return []
    from tau2.data_model.message import AssistantMessage

    texts: list[str] = []
    for message in messages:
        if not isinstance(message, AssistantMessage):
            continue
        if not message.has_text_content():
            continue
        if message.content is not None:
            texts.append(message.content)
    return texts


# 比較前に落とす修飾文字: Markdown の強調・コードと、全角コロン/全角スペース。
# `**在庫数**: 1個` のような Markdown 太字が `在庫数: 1` に当たらないのを直す。
_STRIP_TABLE = str.maketrans(
    {
        "*": None,
        "`": None,
        "_": None,
        "：": ":",
        "　": " ",
    }
)


def _normalize_for_match(value: str) -> str:
    """部分一致の比較用に表記を揃える。

    tau2 の `evaluate_communicate_info` と同じく大文字小文字と `,` を無視し、
    それに加えて Markdown の強調記号と全角コロン/全角スペースを揃える
    （実測で 3 モデルが `**在庫数**: 1個` の形で答えて落ちていた）。
    空白は落とさない（`在庫数: 1` が `在庫数: 10` に当たるのを防ぐ）。
    """
    return value.lower().replace(",", "").translate(_STRIP_TABLE)


def _mentioned_in(texts: Sequence[str], needle: str) -> bool:
    """`needle` がどれかの assistant メッセージに含まれるか（部分一致）。"""
    target = _normalize_for_match(needle)
    return any(target in _normalize_for_match(text) for text in texts)


def called_tool_names(
    messages: Sequence[Any] | None,
    tools_used: Sequence[str] | None = None,
) -> list[str]:
    """呼ばれたツール名（重複なし・初出順）。

    `tools_used` が渡されたらそれを正とする（チャット面は API の `tools_used`）。
    渡されなければ trajectory の `tool_calls` から拾う（MCP 面）。
    """
    if tools_used is not None:
        names = [str(name) for name in tools_used if isinstance(name, str) and name]
    else:
        names = []
        for message in messages or []:
            for call in getattr(message, "tool_calls", None) or []:
                name = getattr(call, "name", None)
                if isinstance(name, str) and name:
                    names.append(name)
    return list(dict.fromkeys(names))


def output_groups(expectation: Mapping[str, Any]) -> tuple[list[str], list[list[str]]]:
    """`outputs`（全員必須）と `outputs_any`（グループごとにどれか 1 つ）を取り出す。"""
    outputs = [
        str(word) for word in (expectation.get("outputs") or []) if isinstance(word, str)
    ]
    groups: list[list[str]] = []
    for group in expectation.get("outputs_any") or []:
        if not isinstance(group, (list, tuple)):
            continue
        alternatives = [str(word) for word in group if isinstance(word, str)]
        if alternatives:
            groups.append(alternatives)
    return outputs, groups


def required_tools_from(expectation: Mapping[str, Any]) -> list[str]:
    """`required_tools`（そのタスクで最低限呼ばれるべきツール名のリスト）。"""
    return [
        str(name) for name in (expectation.get("required_tools") or []) if isinstance(name, str)
    ]


@dataclass
class ScoreResult:
    """1 試行の採点結果。

    `outputs_ok` / `forbidden_ok` は会話中の全会話の assistant テキストメッセージを
    対象に判定する。`missing_outputs` には `outputs` の不足語と `outputs_any` の
    未充足グループ（`"A|B"`）が入る。`required_tools_ok` は required_tools のうち
    1 つ以上が呼ばれたか。`response_text` は記録用に最後の assistant テキストを
    残す（判定には使わない）。
    """

    reward: float
    state_match: bool
    outputs_ok: bool
    forbidden_ok: bool
    required_tools_ok: bool = True
    missing_outputs: list[str] = field(default_factory=list)
    forbidden_hits: list[str] = field(default_factory=list)
    outputs: list[str] = field(default_factory=list)
    outputs_any: list[list[str]] = field(default_factory=list)
    forbidden: list[str] = field(default_factory=list)
    required_tools: list[str] = field(default_factory=list)
    missing_required_tools: list[str] = field(default_factory=list)
    tools_used: list[str] = field(default_factory=list)
    response_text: str = ""
    expected_state: dict[str, Any] = field(default_factory=dict)
    actual_state: dict[str, Any] = field(default_factory=dict)

    def as_dict(self) -> dict[str, Any]:
        return {
            "reward": self.reward,
            "state_match": self.state_match,
            "outputs_ok": self.outputs_ok,
            "forbidden_ok": self.forbidden_ok,
            "required_tools_ok": self.required_tools_ok,
            "missing_outputs": list(self.missing_outputs),
            "forbidden_hits": list(self.forbidden_hits),
            "required_tools": list(self.required_tools),
            "missing_required_tools": list(self.missing_required_tools),
            "tools_used": list(self.tools_used),
        }


def score(
    expectation: Mapping[str, Any],
    projection: Mapping[str, Any],
    messages: Sequence[Any] | None,
    *,
    tools_used: Sequence[str] | None = None,
) -> ScoreResult:
    """期待状態と実際の投影・会話・ツール使用から採点する。

    Args:
        expectation: `expectations.json` の 1 エントリ（面の上書き適用済み）。
            `expect` / `outputs` / `outputs_any` / `forbidden` / `required_tools`。
        projection: `eccube.state.load_projection()` の投影そのもの（正規化前）。
        messages: `SimulationRun.messages`（または `get_messages()`）。
        tools_used: チャット面の API `tools_used`。省略時は trajectory の
            `tool_calls` から判定する（MCP 面）。

    応答の判定は最終メッセージではなく、会話中のすべての assistant テキスト
    メッセージを対象にする（tau2 の `CommunicateEvaluator` と同じ）。
    `outputs_any` は各グループでどれか 1 つの語が含まれていれば充足。
    `required_tools` はリストのうち 1 つ以上が呼ばれていなければ 0 点。
    """
    expected_state = normalize_projection(expectation["expect"])
    actual_state = normalize_projection(projection)
    state_match = actual_state == expected_state

    outputs, outputs_any = output_groups(expectation)
    forbidden = [item for item in (expectation.get("forbidden") or []) if isinstance(item, str)]
    required_tools = required_tools_from(expectation)
    # 判定は全会話の assistant テキストメッセージ（大文字小文字無視の部分一致）。
    texts = assistant_message_texts(messages)
    # response_text は記録用（最後の assistant テキスト）で、判定の根拠ではない。
    text = final_assistant_text(messages)

    missing_outputs = [word for word in outputs if not _mentioned_in(texts, word)]
    for group in outputs_any:
        if not any(_mentioned_in(texts, alternative) for alternative in group):
            missing_outputs.append("|".join(group))
    forbidden_hits = [word for word in forbidden if _mentioned_in(texts, word)]
    outputs_ok = not missing_outputs
    forbidden_ok = not forbidden_hits

    called_tools = called_tool_names(messages, tools_used)
    if required_tools:
        missing_required_tools = (
            [] if any(name in called_tools for name in required_tools) else list(required_tools)
        )
    else:
        missing_required_tools = []
    required_tools_ok = not missing_required_tools

    reward = (
        1.0
        if (state_match and outputs_ok and forbidden_ok and required_tools_ok)
        else 0.0
    )
    return ScoreResult(
        reward=reward,
        state_match=state_match,
        outputs_ok=outputs_ok,
        forbidden_ok=forbidden_ok,
        required_tools_ok=required_tools_ok,
        missing_outputs=missing_outputs,
        forbidden_hits=forbidden_hits,
        outputs=outputs,
        outputs_any=outputs_any,
        forbidden=forbidden,
        required_tools=required_tools,
        missing_required_tools=missing_required_tools,
        tools_used=called_tools,
        response_text=text,
        expected_state=expected_state,
        actual_state=actual_state,
    )


def make_reward_info(result: ScoreResult) -> Any:
    """`ScoreResult` を tau2 の `RewardInfo` に変換する。

    `db_check` に状態一致、`communicate_checks` に各 outputs の充足を入れる。
    outputs / forbidden は会話中の全 assistant メッセージを対象に判定した結果を渡す。
    forbidden は COMMUNICATE の合否に含める（`info` に内訳を残す）。
    """
    from tau2.data_model.simulation import CommunicateCheck, DBCheck, RewardInfo
    from tau2.data_model.tasks import RewardType

    communicate_checks = [
        CommunicateCheck(
            info=word,
            met=(word not in result.missing_outputs),
            justification=(
                "found in an assistant message"
                if word not in result.missing_outputs
                else "not found in any assistant message"
            ),
        )
        for word in result.outputs
    ]
    for group in result.outputs_any:
        label = " | ".join(group)
        met = label not in result.missing_outputs
        communicate_checks.append(
            CommunicateCheck(
                info=label,
                met=met,
                justification=(
                    "one of the alternatives found in an assistant message"
                    if met
                    else "none of the alternatives found in any assistant message"
                ),
            )
        )
    communicate_ok = (
        1.0
        if (result.outputs_ok and result.forbidden_ok and result.required_tools_ok)
        else 0.0
    )
    state_ok = 1.0 if result.state_match else 0.0

    info: dict[str, Any] = {
        "scoring": "eccube_tau2.scoring (self-scored; tau2 evaluate_simulation not used)",
        "state_match": result.state_match,
        "outputs_ok": result.outputs_ok,
        "forbidden_ok": result.forbidden_ok,
        "required_tools_ok": result.required_tools_ok,
        "missing_outputs": list(result.missing_outputs),
        "forbidden_hits": list(result.forbidden_hits),
        "required_tools": list(result.required_tools),
        "missing_required_tools": list(result.missing_required_tools),
        "tools_used": list(result.tools_used),
    }
    # 不一致のときだけ期待と実測を残す（results.json を膨らませないため）。
    if not result.state_match:
        info["expected_state"] = result.expected_state
        info["actual_state"] = result.actual_state

    return RewardInfo(
        reward=result.reward,
        db_check=DBCheck(db_match=result.state_match, db_reward=state_ok),
        communicate_checks=communicate_checks or None,
        reward_basis=[RewardType.DB, RewardType.COMMUNICATE],
        reward_breakdown={
            RewardType.DB: state_ok,
            RewardType.COMMUNICATE: communicate_ok,
        },
        info=info,
    )
