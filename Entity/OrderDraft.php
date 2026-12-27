<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Plugin\AiChatAssistant42\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * AI が提示した注文ドラフト（`prepare_order` の結果）。
 *
 * 確定（`place_order`）までの 15 分間だけ意味を持つ一時データで、
 * 金額は「提示時点のスナップショット」として保存する。確定時に同じ明細で
 * 再計算し、5 つの金額が一致しなければ注文を作らない。
 *
 * AI に渡すのは生の token だけで、ここには SHA-256 hex しか入れない。
 * 氏名・電話番号は持たない（確定時に Customer から取り、個人情報を複製しない）。
 *
 * create_date / update_date は EC-CUBE の SaveEventSubscriber が
 * prePersist / preUpdate で設定する（他のプラグイン Entity と同じ扱い）。
 *
 * @ORM\Entity
 * @ORM\Table(
 *     name="plg_ai_chat_assistant_order_draft",
 *     uniqueConstraints={
 *         @ORM\UniqueConstraint(name="uniq_order_draft_token", columns={"token_hash"})
 *     },
 *     indexes={
 *         @ORM\Index(name="idx_order_draft_customer", columns={"customer_id"}),
 *         @ORM\Index(name="idx_order_draft_order_no", columns={"order_no"})
 *     }
 * )
 */
class OrderDraft extends \Eccube\Entity\AbstractEntity
{
    /** 提示済み。`place_order` を待っている。 */
    public const STATUS_PREPARED = 1;

    /** 確定済み。応答に order_no を含む。 */
    public const STATUS_PLACED = 2;

    /** 失効（同会員の新しい prepare_order、または期限切れ）。監査用に行は残す。 */
    public const STATUS_EXPIRED = 3;

    /**
     * 確定処理中（排他フラグ）。
     *
     * 条件付き UPDATE で prepared → placing に倒せた 1 本だけが確定を続行する。
     */
    public const STATUS_PLACING = 4;

    /** ドラフトの有効期間（分）。 */
    public const DRAFT_TTL_MINUTES = 15;

    /** 注文の経路: MCP クライアント（ChatGPT / Claude 等）からの直接接続。 */
    public const CHANNEL_MCP_DIRECT = 'mcp_direct';

    /** 注文の経路: ゲートウェイ（ChatGPT プラグイン）経由。 */
    public const CHANNEL_MCP_GATEWAY = 'mcp_gateway';

    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer", options={"unsigned":true})
     */
    private ?int $id = null;

    /**
     * @ORM\Column(type="integer", options={"unsigned":true})
     */
    private int $customer_id;

    /**
     * 生 token の SHA-256 hex（64 文字）。
     *
     * MySQL では大文字小文字を区別するためマイグレーションが `utf8mb4_bin` を
     * 指定する。ただし Entity 側に `options={"collation":"utf8mb4_bin"}` を
     * 宣言すると、Doctrine は PostgreSQL / SQLite でも
     * `COLLATE utf8mb4_bin` を出力し、どちらの DB にも存在しない照合順序なので
     * schema 同期が失敗する（SQLite で実測: `no such collation sequence`）。
     * そのため照合順序はマイグレーション（PlatformDdl）側だけで指定し、ここには
     * 書かない。
     *
     * @ORM\Column(type="string", length=64)
     */
    private string $token_hash;

    /**
     * 管理者が設定した支払方法（`Config::mcp_order_payment_id` のスナップショット）。
     *
     * @ORM\Column(type="integer", options={"unsigned":true})
     */
    private int $payment_id;

    /**
     * @ORM\Column(type="integer", options={"unsigned":true})
     */
    private int $pref_id;

    /**
     * @ORM\Column(type="string", length=255)
     */
    private string $addr01;

    /**
     * @ORM\Column(type="string", length=255, nullable=true)
     */
    private ?string $addr02 = null;

    /**
     * @ORM\Column(type="decimal", precision=12, scale=2, options={"default":0})
     */
    private string $subtotal = '0';

    /**
     * @ORM\Column(type="decimal", precision=12, scale=2, options={"default":0})
     */
    private string $delivery_fee_total = '0';

    /**
     * 決済手数料（一致検証に必要）。
     *
     * @ORM\Column(type="decimal", precision=12, scale=2, options={"default":0})
     */
    private string $charge = '0';

    /**
     * 税額（一致検証に必要）。
     *
     * @ORM\Column(type="decimal", precision=12, scale=2, options={"default":0})
     */
    private string $tax = '0';

    /**
     * @ORM\Column(type="decimal", precision=12, scale=2, options={"default":0})
     */
    private string $total = '0';

    /**
     * @ORM\Column(type="datetimetz")
     */
    private ?\DateTimeInterface $expires_at = null;

    /**
     * @ORM\Column(type="smallint", options={"default":1})
     */
    private int $status = self::STATUS_PREPARED;

    /**
     * 確定した受注の注文番号（`dtb_order.order_no`）。確定前は null。
     *
     * 受注と 1:1 で結ぶ値。管理画面のレポートはこの列で受注を引き、
     * チャット経由の注文を集計する。
     *
     * @ORM\Column(type="string", length=255, nullable=true)
     */
    private ?string $order_no = null;

    /**
     * 注文の経路。`CHANNEL_MCP_DIRECT` または `CHANNEL_MCP_GATEWAY`。確定前は null。
     *
     * @ORM\Column(type="string", length=16, nullable=true)
     */
    private ?string $channel = null;

    /**
     * @ORM\Column(type="datetimetz")
     */
    private ?\DateTimeInterface $create_date = null;

    /**
     * @ORM\Column(type="datetimetz")
     */
    private ?\DateTimeInterface $update_date = null;

    /**
     * 購入フローに渡す明細（`OrderLine`）。DB にはマッピングしない作業用の値。
     *
     * `prepare_order` は検証済みの明細をセットして見積りだけを行い、
     * `place_order` は DB の明細（`OrderDraftItem`）を商品検証し直してからセットする。
     *
     * @var \Plugin\AiChatAssistant42\Service\OrderLine[]
     */
    private array $orderLines = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCustomerId(): int
    {
        return $this->customer_id;
    }

    public function setCustomerId(int $customerId): self
    {
        $this->customer_id = $customerId;
        return $this;
    }

    /** @return string SHA-256 hex（64 文字）。生 token ではない。 */
    public function getTokenHash(): string
    {
        return $this->token_hash;
    }

    public function setTokenHash(string $tokenHash): self
    {
        $this->token_hash = $tokenHash;
        return $this;
    }

    public function getPaymentId(): int
    {
        return $this->payment_id;
    }

    public function setPaymentId(int $paymentId): self
    {
        $this->payment_id = $paymentId;
        return $this;
    }

    public function getPrefId(): int
    {
        return $this->pref_id;
    }

    public function setPrefId(int $prefId): self
    {
        $this->pref_id = $prefId;
        return $this;
    }

    public function getAddr01(): string
    {
        return $this->addr01;
    }

    public function setAddr01(string $addr01): self
    {
        $this->addr01 = $addr01;
        return $this;
    }

    public function getAddr02(): ?string
    {
        return $this->addr02;
    }

    public function setAddr02(?string $addr02): self
    {
        $this->addr02 = ($addr02 === null || $addr02 === '') ? null : $addr02;
        return $this;
    }

    public function getSubtotal(): int
    {
        return (int) $this->subtotal;
    }

    public function setSubtotal(int $subtotal): self
    {
        $this->subtotal = (string) $subtotal;
        return $this;
    }

    public function getDeliveryFeeTotal(): int
    {
        return (int) $this->delivery_fee_total;
    }

    public function setDeliveryFeeTotal(int $deliveryFeeTotal): self
    {
        $this->delivery_fee_total = (string) $deliveryFeeTotal;
        return $this;
    }

    public function getCharge(): int
    {
        return (int) $this->charge;
    }

    public function setCharge(int $charge): self
    {
        $this->charge = (string) $charge;
        return $this;
    }

    public function getTax(): int
    {
        return (int) $this->tax;
    }

    public function setTax(int $tax): self
    {
        $this->tax = (string) $tax;
        return $this;
    }

    public function getTotal(): int
    {
        return (int) $this->total;
    }

    public function setTotal(int $total): self
    {
        $this->total = (string) $total;
        return $this;
    }

    public function getExpiresAt(): ?\DateTimeInterface
    {
        return $this->expires_at;
    }

    public function setExpiresAt(\DateTimeInterface $expiresAt): self
    {
        $this->expires_at = $expiresAt;
        return $this;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function setStatus(int $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getOrderNo(): ?string
    {
        return $this->order_no;
    }

    public function setOrderNo(?string $orderNo): self
    {
        $this->order_no = $orderNo === '' ? null : $orderNo;
        return $this;
    }

    public function getChannel(): ?string
    {
        return $this->channel;
    }

    public function setChannel(?string $channel): self
    {
        $this->channel = $channel === '' ? null : $channel;
        return $this;
    }

    public function getCreateDate(): ?\DateTimeInterface
    {
        return $this->create_date;
    }

    public function setCreateDate(\DateTimeInterface $createDate): self
    {
        $this->create_date = $createDate;
        return $this;
    }

    public function getUpdateDate(): ?\DateTimeInterface
    {
        return $this->update_date;
    }

    public function setUpdateDate(\DateTimeInterface $updateDate): self
    {
        $this->update_date = $updateDate;
        return $this;
    }

    /** @return \Plugin\AiChatAssistant42\Service\OrderLine[] 保存されない作業用の明細 */
    public function getOrderLines(): array
    {
        return $this->orderLines;
    }

    /**
     * @param \Plugin\AiChatAssistant42\Service\OrderLine[] $orderLines
     */
    public function setOrderLines(array $orderLines): self
    {
        $this->orderLines = $orderLines;
        return $this;
    }
}
