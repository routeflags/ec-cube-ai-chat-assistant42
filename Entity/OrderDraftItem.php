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
 * 注文ドラフトの明細（規格 1 行）。
 *
 * `unit_price` は提示時点の税抜単価（`ProductClass::getPrice02()`）。
 * 確定時に `place_order` が `product_class_id` ごとの数量と単価をこの値と
 * 突き合わせる（2 明細の値上がり・値下がりが相殺されても検出するため）。
 * 商品名・型番は確定時に ProductClass からコピーするため持たない。
 *
 * @ORM\Entity
 * @ORM\Table(
 *     name="plg_ai_chat_assistant_order_draft_item",
 *     indexes={
 *         @ORM\Index(name="idx_order_draft_item_draft", columns={"draft_id"})
 *     }
 * )
 */
class OrderDraftItem extends \Eccube\Entity\AbstractEntity
{
    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer", options={"unsigned":true})
     */
    private ?int $id = null;

    /**
     * 親ドラフト。列は `draft_id` のまま（マイグレーションと一致）。
     *
     * `prepare_order` がドラフトと明細を 1 回の flush で保存できるよう、
     * ID をスカラーで持たず関連で持つ（flush 時に draft の IDENTITY id を
     * Doctrine が解決する）。
     *
     * @ORM\ManyToOne(targetEntity=OrderDraft::class)
     * @ORM\JoinColumn(name="draft_id", referencedColumnName="id", nullable=false)
     */
    private ?OrderDraft $draft = null;

    /**
     * @ORM\Column(type="integer", options={"unsigned":true})
     */
    private int $product_class_id;

    /**
     * @ORM\Column(type="decimal", precision=12, scale=2, options={"default":0})
     */
    private string $quantity = '0';

    /**
     * @ORM\Column(type="decimal", precision=12, scale=2, options={"default":0})
     */
    private string $unit_price = '0';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDraft(): ?OrderDraft
    {
        return $this->draft;
    }

    public function setDraft(OrderDraft $draft): self
    {
        $this->draft = $draft;
        return $this;
    }

    public function getDraftId(): ?int
    {
        return $this->draft?->getId();
    }

    public function getProductClassId(): int
    {
        return $this->product_class_id;
    }

    public function setProductClassId(int $productClassId): self
    {
        $this->product_class_id = $productClassId;
        return $this;
    }

    public function getQuantity(): int
    {
        return (int) $this->quantity;
    }

    public function setQuantity(int $quantity): self
    {
        $this->quantity = (string) $quantity;
        return $this;
    }

    public function getUnitPrice(): int
    {
        return (int) $this->unit_price;
    }

    public function setUnitPrice(int $unitPrice): self
    {
        $this->unit_price = (string) $unitPrice;
        return $this;
    }
}
