# AI Chat Assistant for EC-CUBE 4.2 / 4.3

![AI Chat Assistant for EC-CUBE 4.2/4.3](Resource/images/readme-hero.png)

![EC-CUBE](https://img.shields.io/badge/EC--CUBE-4.2%20%7C%204.3-orange)
![Symfony](https://img.shields.io/badge/Symfony-5.4%20%7C%206.4-black)
![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-777BB4)
![License](https://img.shields.io/badge/license-GPL--2.0--only-green)
![MCP](https://img.shields.io/badge/MCP-Streamable%20HTTP-2ec9bb)
![WebMCP](https://img.shields.io/badge/WebMCP-Supported-2ec9bb)
![E2E](https://img.shields.io/badge/E2E-Playwright-brightgreen)

**An open-source AI commerce assistant for EC-CUBE that answers customer questions using your product catalog and store-specific knowledge.**

It supports OpenAI, Anthropic Claude, and Google Gemini, enabling AI-powered product discovery, product comparison, stock inquiries, and multi-turn conversations directly within your EC-CUBE storefront.

It also supports both **MCP (Model Context Protocol) and WebMCP**, allowing EC-CUBE capabilities to be exposed not only through the traditional chat interface, but also to external MCP clients, AI agents, and browser-based AI.

[日本語 README](Documents/README.ja.md)

---

## Overview

Online stores repeatedly receive questions from customers before they make a purchase:

> "Is this product in stock?"

> "Which product would you recommend for a beginner?"

> "What's the difference between these two products?"

> "Can you recommend something within my budget?"

AI Chat Assistant uses your EC-CUBE product data and store-specific knowledge to answer these questions in natural language.

It maintains conversational context within the same session, enabling follow-up interactions such as:

```text
"Show me some products for beginners."
              ↓
"Which one is the cheapest?"
              ↓
"Is that one in stock?"
```

When AI alone cannot resolve a customer's question, the conversation can also be escalated to human support.

**The plugin goes beyond automated product guidance: it provides conversation analytics, FAQ improvement workflows, and human escalation directly from the EC-CUBE administration panel.**

---

# Philosophy

Technical debt is usually discussed in software engineering, but we believe the same structural problem can exist in society.

Rules, institutions, and systems that remain unchanged while the world around them evolves can accumulate a form of **social technical debt**.

Open-source development provides one useful model for addressing this problem: make systems visible, allow people to inspect them, propose changes, test alternatives, and continuously improve them.

This idea also influences how we approach this project and our broader open-source work.

[Read: **Technical Debt Exists in Society, Too**](https://www.thch-vape.shop/guide/column/git-log--oneline--all--society)

---

# Key Features

* AI-powered product search and guidance
* Product comparison and stock inquiries
* Multi-turn conversations
* OpenAI support
* Anthropic Claude support
* Google Gemini support
* Store-specific knowledge base
* Hybrid AI + predefined responses
* Conversation history
* Usage analytics and reports
* Human support escalation by email
* Notifications
* Access control
* MCP Server
* MCP Streamable HTTP
* WebMCP
* MCP Discovery
* Rate limiting
* Security protections
* Responsive desktop and mobile interface

---

# AI-Powered Product Guidance

AI Chat Assistant uses your EC-CUBE product data to help customers discover and compare products.

It can work with information such as:

* Product names
* Prices
* Stock availability
* Categories
* Product search
* Product comparison
* Multi-turn conversation context

Unlike a generic AI chatbot, the assistant can answer questions using the actual commerce data registered in your EC-CUBE store.

---

# Three AI Providers

The plugin supports three major AI providers.

### OpenAI

Use supported OpenAI models — GPT-6 (`gpt-6-sol`, `gpt-6.1-terra`, `gpt-6-luna`), GPT-5.4 (`gpt-5.4`, `gpt-5.4-mini`, `gpt-5.4-nano`), and GPT-4o (`gpt-4o`, `gpt-4o-mini`).

### Anthropic

Use supported Anthropic Claude models — Claude 5.6 / 5.5 (Sonnet, Opus, Haiku), plus `claude-sonnet-5` and `claude-haiku-4-5-20251001`.

### Google Gemini

Use supported Google Gemini models — Gemini 4 (`gemini-4-carbon`, `gemini-4-neon`, `gemini-4-helium`), Gemini 3.8 / 3.7 Flash, and the older Flash models.

The provider and model can be selected from the EC-CUBE administration panel.

Model definitions live in `Resource/config/ai_models.json` and can also be updated through an external JSON file, so new models can be added without a plugin release. Provider- and generation-specific API differences (such as `max_tokens_param` and `reasoning_effort_with_tools`) are data fields in the same file — adding a model does not require code changes. Retired models that return 404 (for example `gemini-4-argon`) are not listed.

---

# MCP / WebMCP

AI Chat Assistant supports both **MCP and WebMCP** in addition to the standard storefront chat interface.

```text
                    ┌─────────────────┐
                    │     EC-CUBE     │
                    │ Commerce Data   │
                    └────────┬────────┘
                             │
               ┌─────────────┼─────────────┐
               │             │             │
               ▼             ▼             ▼
         Chat Widget     MCP Server      WebMCP
               │             │             │
               ▼             ▼             ▼
           Customer      MCP Client    Browser / AI
                             │
                             ▼
                          AI Agent
```

This architecture makes EC-CUBE commerce data and capabilities available through multiple AI interfaces.

---

## MCP Server

The plugin provides an MCP Server that allows external MCP-compatible clients and AI agents to interact with EC-CUBE.

### Transport

```text
Streamable HTTP
```

### Endpoints

```text
POST /mcp
GET /.well-known/mcp.json
```

### MCP Operations

The server supports core MCP operations including:

```text
initialize
tools/list
tools/call
```

An MCP client can connect to the server, discover the available tools, and invoke EC-CUBE capabilities through those tools.

```text
AI Agent
    │
    ▼
initialize
    │
    ▼
tools/list
    │
    ▼
Discover available tools
    │
    ▼
tools/call
    │
    ▼
EC-CUBE
```

---

## MCP Tools

The MCP server exposes 11 tools.

### Product catalog (`catalog.read`)

| Tool | Description |
| --- | --- |
| `search_products` | Search products by keyword and category |
| `get_product_detail` | Product details (variants, stock, categories, images, tags) |
| `get_stock` | Stock per product class |
| `get_categories` | Category hierarchy |
| `get_category_products` | Products in a category |
| `get_tags` | List of tags |
| `search_by_tag` | Products with a tag |

### Order history (`orders.read`, OAuth)

| Tool | Description |
| --- | --- |
| `get_order_history` | Order history of the signed-in member |
| `get_order_detail` | Details of one of the member's orders |

### Order placement (`orders.write`, OAuth)

| Tool | Description |
| --- | --- |
| `prepare_order` | Validate items and totals and preview the order |
| `place_order` | Place the order from a preview |

---

## Authentication and OAuth

* `GET /.well-known/mcp.json` (Discovery) is public. `OPTIONS /mcp` (CORS preflight) is also unauthenticated.
* `POST /mcp` **always requires authentication**, even when no connection token is configured.
  Accepted credentials are a connection token configured in the plugin settings
  (`Authorization: Bearer <token>` or `X-MCP-Token: <token>`) or an OAuth access token (`Authorization: Bearer <token>`).
  Unauthenticated requests receive `401` with a `WWW-Authenticate` challenge (`resource_metadata`).
  Authentication failures are recorded in the audit log and as a warning log entry (reason code and hashed IP only).
* ChatGPT / Claude connect through OAuth 2.1: the member signs in to the store, approves the consent screen,
  and the client receives tokens bound to that member (PKCE `S256`, authorization code + refresh token).
* Scopes: `catalog.read` (product catalog), `orders.read` (order history), `orders.write` (order placement).
* Endpoints: `/ai-chat-assistant/oauth/authorize`, `/token`, `/revoke`, `/register` (dynamic client registration),
  and metadata documents under `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server`.
* CORS: `Access-Control-Allow-Origin` is **not** returned by default. To call `/mcp` directly from a browser,
  add the allowed origins in the plugin settings (`mcp_allowed_origins`). Server-to-server clients such as ChatGPT / Claude are unaffected.

### Order tool constraints

Order tools are conservative by design and only work for a member authenticated by OAuth.
The shared connection token cannot read or place orders.

* Order total must be **50,000 JPY or less** (including shipping and fees).
* The payment method is the **single method the store administrator selected** in the plugin settings.
  The AI cannot choose a payment method. Until one is selected, the order tools are unavailable.
* The delivery address is the **member's registered default address** only.
* `place_order` only accepts a preview (draft) created by `prepare_order`.

---

## MCP Discovery

The plugin exposes MCP discovery information through:

```text
GET /.well-known/mcp.json
```

MCP clients and AI agents can use this endpoint to discover the MCP Server endpoint and transport information.

---

## WebMCP

The plugin also supports **WebMCP**.

While the MCP Server exposes EC-CUBE capabilities to external AI agents through a server-side interface, WebMCP provides an interface between the EC-CUBE storefront and AI running in or interacting with the browser.

```text
EC-CUBE Storefront
        │
        ▼
      WebMCP
        │
        ▼
Browser / AI Agent
```

This makes it possible to move beyond the traditional interaction model:

```text
Human
  ↓
Chat Widget
  ↓
AI
  ↓
EC-CUBE
```

and support another path:

```text
Browser AI / AI Agent
        ↓
      WebMCP
        ↓
     EC-CUBE
```

EC-CUBE capabilities can therefore be exposed directly to AI agents operating in the context of the storefront.

---

## MCP vs. WebMCP

|                     | MCP Server                                  | WebMCP                                       |
| ------------------- | ------------------------------------------- | -------------------------------------------- |
| Primary environment | Server                                      | Browser / Web page                           |
| Primary consumer    | MCP clients / AI agents                     | Browser-based AI                             |
| EC-CUBE connection  | HTTP MCP endpoint                           | Storefront                                   |
| Main purpose        | Expose commerce capabilities to external AI | Expose page/store capabilities to browser AI |
| Plugin support      | Supported                                   | Supported                                    |

By supporting both, EC-CUBE can evolve from an **e-commerce platform with an AI chatbot** into a **commerce platform that AI agents can interact with directly**.

---

# Benchmark

We measure two independent things and publish them separately — never summed into one score:

- **Amazon ESCI** — the quality of the assistant's product search and ranking.
- **τ²-bench** — whether the assistant completes orders correctly in a customer conversation
  (database state, answer, tool use).

## Amazon ESCI — product search and ranking quality

[Amazon ESCI](https://github.com/amazon-science/esci-data) is the public shopping-query relevance
dataset behind the KDD Cup 2022 ESCI challenge. We run its official Task 1 (Japanese queries,
`product_locale=jp`, `small_version=1`) against EC-CUBE on two tracks that answer different
questions:

- **Track B — search the live catalogue.** The assistant answers from EC-CUBE's own catalogue
  (79,957 products) through the stock EC-CUBE search, through MCP tools with an LLM, or through
  the web chat API.
- **Track A — re-rank ESCI candidates.** An LLM reorders the candidate list ESCI supplies, in the
  official Task 1 format, next to baselines run on the same candidates.

**Track A and Track B are different tasks** (ordering a known candidate set vs. searching the whole
catalogue). Read them separately; do not compare numbers across tracks. The numbers land at about
0.89 for Track A (re-ranking) and 0.35–0.44 for Track B (catalogue search).

![Amazon ESCI nDCG: Track B catalogue search and Track A candidate re-ranking](Resource/images/bench-esci.svg)

### Track B — EC-CUBE catalogue search (1 trial, after the search and chat changes)

| Surface | `esci_repo_ndcg` | `esci_challenge_ndcg` |
| --- | ---: | ---: |
| `ec-cube-standard` — stock EC-CUBE search, no LLM | 0.3466 | 0.3363 |
| `chat+llm` — web chat API | 0.3523 | 0.3398 |
| `mcp+llm` — LLM with MCP tools | **0.4362** | **0.4227** |

Before the search and chat changes the same three surfaces scored 0.0963 / 0.3208 /
0.2066 (old S4, 3 trials; [Documents/ESCI_BENCH_RESULTS.md](Documents/ESCI_BENCH_RESULTS.md) §4.1).

### Track A — ESCI candidate re-ranking (official Task 1 format, 3 trials)

| Ranker | `esci_repo_ndcg` | `esci_challenge_ndcg` |
| --- | ---: | ---: |
| `random` — deterministic shuffle | 0.7468 | 0.7707 |
| `bm25-full` — title + description + attributes | 0.8420 | 0.8549 |
| `bm25-title` — title only | 0.8441 | 0.8574 |
| `llm-candidates` — title + full product text | 0.8884 | 0.8986 |
| `llm-candidates` — title only | **0.8949** | **0.9053** |

### What this shows

- **MCP tools remain the strongest of the three search surfaces.** `mcp+llm` reaches
  0.4362, ahead of the web chat API (0.3523) and the stock EC-CUBE search (0.3466). Stock
  search used to match the whole query with `LIKE` and mostly return nothing; it now
  splits the query into terms (`OR`) and re-ranks the candidates with BM25.
- **The LLM re-ranker is ahead of the classic baselines on the official task.** Title-only
  `llm-candidates` scores 0.8949 against 0.8441 for BM25 on titles and 0.7468 for a random shuffle,
  with about a quarter of the input tokens that title + full text needs (0.8884).
- **Externally comparable.** ESCI provides the task, the labels and the baseline idea (random,
  BM25); random and BM25 are implemented and measured here on the same candidates under the same
  conditions, so the numbers can be read against a task the research community also uses.

### Conditions and notes

- Model `openai/gpt-6-luna`; test split 3,123 queries / 88,789 judgements. **Track B is 1 trial
  per surface (3,123 episodes), measured after the search and chat changes (T6b/T6c) and the
  harness fix (T7); Track A is the earlier 3-trial run (9,369 episodes per surface).**
  `llm-candidates` and `mcp+llm` use `seed=300`, `reasoning_effort=none` and
  `max_completion_tokens=1600`; `chat+llm` goes through the product and uses
  `Config::max_tokens` (default 4096), sending neither `seed` nor `temperature`. Failures
  (empty answer, API error) score 0 and stay in the full-query denominator.
- **Track B was re-measured; Track A was not.** T7 removed the tool-result truncation and
  added one final answer turn after `max_tool_calls`, so the Track B numbers are not on the
  same conditions as the earlier run. The before/after comparison, and a same-condition A/B
  at 100 queries, are in
  [Documents/ESCI_BENCH_RESULTS.md](Documents/ESCI_BENCH_RESULTS.md) §4.4.
- `temperature` was requested as 0.0, but gpt-6-luna rejects 0.0, so it is not sent (model default).
- Two nDCG weightings are reported side by side because the upstream repository is inconsistent:
  `esci_repo_ndcg` (E=1, S=0.01, C=0.1, I=0) and `esci_challenge_ndcg` (E=1, S=0.1, C=0.01, I=0).
  Always name which one is used when comparing with outside numbers.
- The published ESCI README's nDCG 0.83 is an overall baseline on a different setup and weighting;
  it is not directly comparable to these values.
- Results: [Documents/ESCI_BENCH_RESULTS.md](Documents/ESCI_BENCH_RESULTS.md) (S3 pilot §3, S4 full
  run §4.1, S4 re-measurement after the changes §4.4, caveats §6). Method, scoring and constraints:
  [bench/esci/README.md](bench/esci/README.md). Issue: #42.

## τ²-bench — orders, conversation and policy compliance

We also measure the assistant with [τ²-bench](https://github.com/sierra-research/tau2-bench)-style
tasks: a simulated customer (the same model, `gpt-4.1-2025-04-14`, for every run) talks to the
assistant, the assistant has to reach the right outcome using the store's own data, and each
episode is scored against the **EC-CUBE database state**, the **answer it gave**, and **whether it
actually used the store's tools**. Every episode starts from a restored database. The harness,
tasks and scoring code are in [`bench/`](bench/README.md); the full report is in
[Documents/TAU_BENCH_RESULTS.md](Documents/TAU_BENCH_RESULTS.md).

| Surface | `openai/gpt-4o` | `anthropic/claude-sonnet-5` | `gemini/gemini-3.6-flash` |
| --- | ---: | ---: | ---: |
| MCP server — pass^1 (19 tasks × 3 trials) | 0.719 | **0.877** | **0.877** |
| MCP server — pass^3 | 0.632 | 0.842 | 0.842 |
| Web chat — pass^1 (7 tasks × 3 trials) | 0.857 | 0.857 | 0.857 |
| Web chat — pass^3 | 0.857 | 0.857 | 0.857 |

*pass^1 = share of episodes scored 1.0 (state + answer + tool use); pass^3 = share of tasks solved
in all three attempts. Measured 2026-12-30/31 against a throw-away EC-CUBE 4.2 store with the plugin
enabled. The per-model chart is in
[Documents/TAU_BENCH_RESULTS.md](Documents/TAU_BENCH_RESULTS.md).*

### What this shows

- **Answers checked against your store, not recalled by the model.** The tasks where refusing is the right
  answer (stock of 1, a sale limit of 2, another customer's order, a suspended product) only score when the
  assistant calls the store's tools first; a confident answer written from general knowledge scores 0. Across
  both surfaces, 35 of the 39 failed episodes were exactly that.
- **No accidental orders.** In 168 of 171 MCP episodes the store ended in exactly the state the task asks for —
  one order when ordering is the job, none when it is not. 3 episodes left an unexpected order or draft.
- **A grounded choice of model.** On the MCP surface Claude Sonnet 5 and Gemini 3.6 Flash reach the same
  pass^1 (0.877), while Gemini costs about a third per episode ($0.020 vs $0.066). GPT-4o is 0.16 behind at
  $0.029.
- **Reproducible.** Tasks, expectations, scoring and the Docker harness ship in [`bench/`](bench/README.md);
  `make bench-run` reproduces these numbers on your own store.

Where it is still weak: when a refusal is the right answer the assistant often skips the lookup, and on the
7 read-only Web chat tasks all three models tie at 0.857 — too few tasks there to separate models.

---

# Hybrid AI + Predefined Responses

Not every customer question needs to be sent to an AI model.

Questions with deterministic answers, such as those about returns, shipping fees, or business hours, can be handled using predefined scenarios.

```text
Customer
   │
   ▼
Question
   │
   ▼
Scenario match?
   │
   ├── YES ──→ Predefined response
   │
   └── NO
        │
        ▼
       AI
        │
        ├── Product data
        └── Store knowledge
             │
             ▼
           Answer
```

Because the AI API is not called for predefined responses, scenarios can help:

* Reduce AI API costs
* Improve response speed
* Keep deterministic answers consistent

---

# Quick Start

You do not need to configure every feature to start using the basic AI chat functionality.

## 1. Install the Plugin

Download the plugin package from GitHub Releases or another supported distribution channel and install it into EC-CUBE.

Using the CLI:

```bash
php bin/console eccube:plugin:install --code=AiChatAssistant42
php bin/console eccube:plugin:enable --code=AiChatAssistant42
```

The plugin can also be enabled from the EC-CUBE administration panel.

---

## 2. Configure an API Key

Open the plugin settings from the EC-CUBE administration panel.

```text
Settings
└── AI Chat Assistant
      └── Plugin Settings
```

Configure an API key for one of the supported providers:

* OpenAI
* Anthropic
* Google Gemini

---

## 3. Enable Chat

Turn on **Enable Chat**.

The AI chat widget will appear on the storefront.

**That's all you need for the basic setup.**

Knowledge, scenarios, notifications, access controls, and other features can be configured as needed.

---

# Customer-Facing Features

## Responsive Chat

The chat widget supports both desktop and mobile devices.

The following properties can be customized to match your storefront:

* Widget color
* Size
* Position
* AI assistant display name
* Initial message

---

## Multi-Turn Conversations

Conversation history is retained within the same session so the assistant can maintain context.

For example:

```text
"Show me products for beginners."
          ↓
"Which one is the cheapest?"
          ↓
"Is that one in stock?"
```

These questions can be handled as a single continuous conversation.

---

## Human Support Escalation

When AI chat cannot resolve a question, the customer can request a response from the store.

```text
AI Chat
   │
   ▼
Unresolved
   │
   ▼
Request email response
   │
   ▼
Store staff
   │
   ▼
Human support
```

The system is designed to hand unresolved conversations over to humans rather than assuming that AI should handle every support request.

---

# Administration Panel

AI configuration, operations, and analytics can all be managed from the EC-CUBE administration panel.

| Page                 | Main Functions                                                    |
| -------------------- | ----------------------------------------------------------------- |
| Dashboard            | Conversations, resolution rate, error rate, average response time |
| Plugin Settings      | AI provider, model, API key, system prompt                        |
| Chat History         | Customer and AI conversations                                     |
| Statistics & Reports | Provider, model, and time-based analytics                         |
| Knowledge Management | FAQs and store-specific information                               |
| Scenario Management  | Keyword-triggered predefined responses                            |
| Access Rules         | IP, time range, blocked words                                     |
| Design Settings      | Color, size, position, display name                               |
| Notification Rules   | Email, Webhook, LINE notifications                                |

---

# Dashboard

The dashboard provides visibility into AI chat operations.

Key metrics include:

* Total conversations
* Resolution rate
* Error rate
* Average response time
* Usage by AI provider
* Usage by AI model
* Requests by time period
* Pending human responses

The goal is not simply to deploy an AI chatbot, but to establish an improvement cycle:

```text
Usage
  ↓
Measurement
  ↓
Analysis
  ↓
Discover common questions
  ↓
Improve knowledge / scenarios
  ↓
Improve answer quality
```

---

# Knowledge Management

Store-specific information that is not available in the EC-CUBE product catalog can be registered as knowledge.

For example:

```text
Title:
Returns and Exchanges

Category:
Returns

Content:
Returns are accepted within seven days of delivery
for unopened products.
```

The AI can then use this information when answering customer questions.

Typical use cases include:

* Returns and exchanges
* Shipping
* Shipping fees
* Payment methods
* Product usage
* Store information
* Store-specific FAQs

---

# Scenario Management

Specific questions can be answered with predefined responses without invoking an AI model.

Example:

```text
Keyword:
return

Match:
contains

Response:
Returns are accepted within seven days of delivery
for unopened products.
```

Supported matching methods:

| Type               | Behavior                         |
| ------------------ | -------------------------------- |
| Exact              | Input must match exactly         |
| Contains           | Input contains the keyword       |
| Regular expression | Match using a regular expression |

When multiple scenarios match, priority determines which response is returned.

---

# Chat History & Analytics

Customer and AI conversations can be reviewed from the administration panel.

Recorded information includes:

* User input
* AI response
* Session
* AI provider
* AI model
* Response time
* Token usage
* Errors
* Tools used
* Human response requests

Conversation history can be used to identify recurring questions and improve the knowledge base and scenarios.

```text
Customer questions
       │
       ▼
Conversation history
       │
       ▼
Identify recurring questions
       │
       ▼
Add knowledge / scenarios
       │
       ▼
Improve answer quality
```

---

# Statistics & Reports

AI chat usage can be analyzed by:

* AI provider
* AI model
* Time period
* Error status
* Response time
* Overall usage

CSV export is also supported.

---

# Access Control

Access rules can be configured to reduce unnecessary requests and abuse of AI APIs.

Supported rules include:

* IP address
* Time range
* Blocked words

Rate limiting is also applied to the MCP HTTP endpoint.

The public storefront APIs (`/api/ai-chat-assistant/*`) have no authentication by design
(API keys cannot be embedded in a public widget), so they are protected by:

* Atomic rate limiting that works across concurrent requests (inter-process lock):
  * `chat`: session `N`/minute and IP `2N`/minute, where `N` is the `rate_limit_per_minute` setting
  * `email-reply-request`: 10/hour per session and per IP
  * `feedback`: 60/hour per IP
* A 32 KiB JSON body limit (`413` when exceeded) in addition to the existing 2000-character `message` limit

---

# Notifications

Notifications can be configured based on support conditions.

Supported channels include:

* Email
* Webhook
* LINE

This can be used to route conversations requiring human attention to store operations.

---

# Security

The plugin includes multiple security measures designed for AI functionality operating within an e-commerce environment.

These include:

* CSRF protection on state-changing authenticated endpoints: admin settings and other admin POSTs
  (EC-CUBE `isTokenValid` + `_token`) and the OAuth consent POST (`_token`). The public chat API
  (`/api/ai-chat-assistant/*`) is stateless and does not use CSRF tokens; it is protected by atomic
  rate limiting and input limits instead
* Masked API key display
* Log anonymization
* Scenario input validation
* Regular-expression injection protection
* Atomic rate limiting across concurrent requests (session / IP / MCP tool buckets)
* Per-IP MCP rate limiting
* Tool-specific MCP rate limiting
* Public chat API input limits (32 KiB JSON body, 2000-character message)
* JSON-RPC 2.0 validation
* Content-Type validation
* SQL wildcard escaping
* Internal error sanitization

MCP error responses are sanitized to prevent internal information such as SQLSTATE messages, Doctrine details, internal database table names, and PHP file paths from being exposed externally.

---

# Testing & Code Quality

The MCP HTTP interface is covered by Playwright E2E tests.

Test coverage includes areas such as:

* MCP Discovery
* `initialize`
* `tools/list`
* `tools/call`
* HTTP request validation
* Error handling
* Rate limiting
* Security-related responses

The PHP codebase uses the following quality tools:

* PHPUnit
* PHP_CodeSniffer
* PHPStan
* PHPMD
* PHPMetrics

Run code quality checks with:

```bash
composer quality
```

To include metrics reporting (as used in CI pipelines):

```bash
composer quality:ci
```

---

# Requirements

## EC-CUBE

* EC-CUBE 4.2 (Symfony 5.4)
* EC-CUBE 4.3 (Symfony 6.4)

## PHP

```text
PHP >= 8.1
```

## Databases

* MySQL
* PostgreSQL
* SQLite (primarily for development and testing)

Compatibility considerations include DBMS-specific differences such as `LIKE` search escaping and boolean handling between MySQL and PostgreSQL.

---

# Architecture

AI Chat Assistant provides multiple ways for humans and AI agents to interact with EC-CUBE.

```text
                       EC-CUBE
                          │
               ┌──────────┴──────────┐
               │                     │
        Product Catalog         Store Knowledge
               │                     │
               └──────────┬──────────┘
                          │
                          ▼
                 AI Chat Assistant
                          │
        ┌─────────────────┼─────────────────┐
        │                 │                 │
        ▼                 ▼                 ▼
     OpenAI           Anthropic          Gemini


        ┌─────────────────────────────────┐
        │        AI Access Layer          │
        └─────────────────────────────────┘

              │             │
      ┌───────┴───────┐     └──────────────┐
      ▼               ▼                    ▼

 Chat Widget      MCP Server             WebMCP
      │               │                    │
      ▼               ▼                    ▼
  Customer       External AI Agent     Browser AI
```

In other words:

```text
Human → Chat → AI → EC-CUBE

AI Agent → MCP → EC-CUBE

Browser AI → WebMCP → EC-CUBE
```

These interaction models are provided within a single EC-CUBE plugin.

---

# Development

Clone the repository:

```bash
git clone https://github.com/routeflags/ec-cube-ai-chat-assistant42.git
cd ec-cube-ai-chat-assistant42
```

Install dependencies:

```bash
composer install
```

Run quality checks:

```bash
composer quality
```

To include metrics reporting (as used in CI pipelines):

```bash
composer quality:ci
```

---

# Project Structure

```text
AiChatAssistant42/
├── Controller/
├── Entity/
├── EventListener/
├── EventSubscriber/
├── Repository/
├── Resource/
├── Service/
├── Command/
├── DoctrineMigrations/
├── Twig/
├── Tests/
├── Documents/
├── e2e/
├── bin/
├── composer.json
└── README.md
```

---

# Changelog

For release history, bug fixes, security improvements, and newly added features, see:

[CHANGELOG](Documents/CHANGELOG.md)

---

# Bug Reports & Feature Requests

Bug reports and feature requests are welcome through GitHub Issues:

https://github.com/routeflags/ec-cube-ai-chat-assistant42/issues

When reporting a bug, please include the following information where possible:

* EC-CUBE version
* PHP version
* Database
* Plugin version
* Steps to reproduce
* Expected behavior
* Actual behavior
* Error logs, excluding sensitive information

---

# Contributing

Issues, bug reports, documentation improvements, and pull requests are welcome.

For substantial changes, please open an Issue to discuss the proposal before implementation.

For pull requests, please consider:

* Consistency with the existing code style
* Adding or updating tests
* Static analysis
* Potential impact on existing functionality

---

# License

This project is released under the **GPL-2.0-only** license.

See the license file in this repository for details.

---

# Developed by

**ROUTE FLAGS Co., Ltd.**

GitHub:

https://github.com/routeflags

Website:

https://blog.routeflags.com/

---

# AI × Commerce × MCP × WebMCP

AI Chat Assistant is more than a chatbot added to an online store.

By connecting EC-CUBE product data, store-specific knowledge, AI models, MCP, and WebMCP, the project brings together:

```text
EC-CUBE
   +
Commerce Data
   +
AI
   +
MCP
   +
WebMCP
```

in a single open-source plugin.

The goal is to move beyond e-commerce where **humans ask AI about products**, toward commerce infrastructure where **AI agents themselves can discover products and interact with store capabilities**.

**Bringing EC-CUBE into the era of agentic commerce.**
