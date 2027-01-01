#!/usr/bin/env python3
"""Render Resource/images/bench-esci.svg from the latest S4 numbers.

Track B values are copied verbatim from Documents/ESCI_BENCH_RESULTS.md §4.4
(T6b/T6c/T7 後の再計測: test 3,123 x 1 trial). Track A values are copied from
§4.1 (S4: test 3,123 x 3 trials, unchanged). Both are
`esci_repo_ndcg` / `esci_challenge_ndcg`; the two panels are different tasks
and different runs, and the chart says so. Re-run after editing those tables:

    python3 bench/esci/scripts/render_bench_esci_svg.py

The SVG is committed; this script is the record of how the chart was built
(single self-contained file, no dependencies).
"""

from pathlib import Path

W = 760
H = 534
LEFT = 32
PLOT_X0 = 218  # bar start (axis)
PLOT_X1 = 716  # bar end for the upper tick
LABEL_X = 210  # surface labels, right-aligned

TEAL = "#10a37f"
GRAY = "#8c959f"
INK = "#1f2328"
MUTED = "#57606a"
GRID = "#d0d7de"

# Track B: search the live catalogue (79,957 products), axis 0..0.50.
# Values: Documents/ESCI_BENCH_RESULTS.md §4.4 (1 trial, after T6b/T6c/T7).
TRACK_B = [
    ("mcp+llm (LLM + MCP tools)", 0.4362, 0.4227, TEAL),
    ("chat+llm (web chat API)", 0.3523, 0.3398, TEAL),
    ("ec-cube-standard (no LLM)", 0.3466, 0.3363, GRAY),
]
TRACK_B_MIN, TRACK_B_MAX, TRACK_B_TICKS = 0.0, 0.50, [0.0, 0.10, 0.20, 0.30, 0.40, 0.50]

# Track A: re-rank the ESCI candidate set (official Task 1 format), axis 0.70..0.95.
# Values: Documents/ESCI_BENCH_RESULTS.md §4.1 (3 trials, earlier run, unchanged).
TRACK_A = [
    ("llm-candidates \u00b7 title-only", 0.8949, 0.9053, TEAL),
    ("llm-candidates \u00b7 title+full", 0.8884, 0.8986, TEAL),
    ("bm25-title", 0.8441, 0.8574, GRAY),
    ("bm25-full", 0.8420, 0.8549, GRAY),
    ("random", 0.7468, 0.7707, GRAY),
]
TRACK_A_MIN, TRACK_A_MAX, TRACK_A_TICKS = 0.70, 0.95, [0.70, 0.75, 0.80, 0.85, 0.90, 0.95]


def esc(s: str) -> str:
    return s.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")


def panel(out, header, axis_note, rows, vmin, vmax, ticks, top):
    """Draw one horizontal-bar panel starting at y=top. Returns the y after ticks."""
    slot = 30
    bar_h = 18
    bottom = top + slot * len(rows)
    out.append(
        f'<text x="{LEFT}" y="{top - 10}" font-size="13" font-weight="700" fill="{INK}">{esc(header)}</text>'
    )
    out.append(
        f'<text x="{PLOT_X1}" y="{top - 10}" font-size="10" fill="{GRAY}" text-anchor="end">{esc(axis_note)}</text>'
    )
    for v in ticks:
        x = PLOT_X0 + (v - vmin) / (vmax - vmin) * (PLOT_X1 - PLOT_X0)
        out.append(
            f'<line x1="{x:.1f}" y1="{top}" x2="{x:.1f}" y2="{bottom}" stroke="{GRID}" stroke-width="1"/>'
        )
        out.append(
            f'<text x="{x:.1f}" y="{bottom + 16}" font-size="11" fill="{MUTED}" text-anchor="middle">{v:.2f}</text>'
        )
    out.append(
        f'<line x1="{PLOT_X0}" y1="{top}" x2="{PLOT_X0}" y2="{bottom}" stroke="{GRAY}" stroke-width="1"/>'
    )
    out.append(
        f'<line x1="{PLOT_X0}" y1="{bottom}" x2="{PLOT_X1}" y2="{bottom}" stroke="{GRAY}" stroke-width="1"/>'
    )
    for i, (label, repo, challenge, color) in enumerate(rows):
        cy = top + slot * i + slot / 2
        x2 = PLOT_X0 + (repo - vmin) / (vmax - vmin) * (PLOT_X1 - PLOT_X0)
        out.append(
            f'<text x="{LABEL_X}" y="{cy + 4:.1f}" font-size="11.5" fill="{INK}" text-anchor="end">{esc(label)}</text>'
        )
        out.append(
            f'<rect x="{PLOT_X0}" y="{cy - bar_h / 2:.1f}" width="{x2 - PLOT_X0:.1f}" height="{bar_h}" rx="3" fill="{color}"/>'
        )
        out.append(
            f'<text x="{x2 + 8:.1f}" y="{cy + 4:.1f}" font-size="12">'
            f'<tspan font-weight="700" fill="{INK}">{repo:.4f}</tspan>'
            f'<tspan font-size="10.5" fill="{MUTED}"> / {challenge:.4f}</tspan></text>'
        )
    return bottom + 16


def render() -> str:
    out = [
        f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{H}" viewBox="0 0 {W} {H}" font-family="Helvetica, Arial, sans-serif">',
        f'<rect width="{W}" height="{H}" rx="10" fill="#ffffff"/>',
        f'<text x="{LEFT}" y="28" font-size="17" font-weight="700" fill="{INK}">Amazon ESCI \u2014 product search and ranking quality (nDCG)</text>',
        f'<text x="{LEFT}" y="47" font-size="11" fill="{MUTED}">openai/gpt-6-luna \u00b7 ESCI Task 1 (product_locale=jp, small_version=1) \u00b7 test 3,123 queries</text>',
        f'<text x="{LEFT}" y="61" font-size="11" fill="{MUTED}">Failures score 0 and stay in the denominator (full-query denominator) \u00b7 higher is better (max 1.000)</text>',
        f'<rect x="{LEFT}" y="72" width="12" height="12" rx="2" fill="{TEAL}"/>',
        f'<text x="{LEFT + 17}" y="82" font-size="12" fill="{INK}">LLM surface (gpt-6-luna)</text>',
        f'<rect x="216" y="72" width="12" height="12" rx="2" fill="{GRAY}"/>',
        f'<text x="233" y="82" font-size="12" fill="{INK}">baseline / no LLM</text>',
    ]
    y = panel(
        out,
        "Track B \u2014 search the EC-CUBE catalogue (79,957 products)",
        "1 trial \u00b7 axis 0\u20130.50",
        TRACK_B,
        TRACK_B_MIN,
        TRACK_B_MAX,
        TRACK_B_TICKS,
        114,
    )
    panel(
        out,
        "Track A \u2014 re-rank the ESCI candidate set (official Task 1 format)",
        "3 trials \u00b7 axis 0.70\u20130.95",
        TRACK_A,
        TRACK_A_MIN,
        TRACK_A_MAX,
        TRACK_A_TICKS,
        y + 40,
    )
    foot = [
        "Bar label = esci_repo_ndcg / esci_challenge_ndcg (ESCI repo weights and KDD Cup 2022 ESCI Challenge weights).",
        "Track B: 1-trial re-measurement after the search and chat changes (T6b/T6c) and the harness fix (T7).",
        "Track A: the earlier 3-trial run, unchanged. Different tasks and runs \u2014 not comparable across panels.",
        "llm-candidates / mcp+llm: seed=300 \u00b7 reasoning_effort=none \u00b7 max_completion_tokens=1600.",
        "Chat: product Config::max_tokens (default 4096), no seed, no temperature.",
        "Source: Documents/ESCI_BENCH_RESULTS.md \u00a74.1 (Track A) / \u00a74.4 (Track B) \u00b7 bench/esci/README.md",
    ]
    for i, line in enumerate(foot):
        out.append(
            f'<text x="{LEFT}" y="{448 + i * 14}" font-size="9.5" fill="{GRAY}">{esc(line)}</text>'
        )
    out.append("</svg>")
    return "\n".join(out) + "\n"


def main() -> None:
    root = Path(__file__).resolve().parents[3]
    target = root / "Resource" / "images" / "bench-esci.svg"
    target.write_text(render(), encoding="utf-8")
    print(f"wrote {target}")


if __name__ == "__main__":
    main()
