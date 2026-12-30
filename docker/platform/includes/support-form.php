<?php

declare(strict_types=1);

defined('MVP_INIT') || exit;
$result = isset($actions['unknown']);
?>
<h2 id="handle">处理工单</h2>
<?php if ($result): ?>
<aside>原码已冻结。本页只登记结果。<?= $ticket['provider'] === 'local'
    ? '此单仅供模拟，禁止操作真实渠道。'
    : '运营须先在原支付渠道查单，用上方退款申请号办理一次全额退款。结果不明时继续查原申请，切勿重复退款。' ?>
部分退款、处理中或账单不符均选结果未知。只有渠道明确未退款且不会继续执行时，才能选失败。</aside>
<?php endif; ?>
<form action="<?= escape_html($detail) ?>" method="post" aria-labelledby="handle">
<input type="hidden" name="csrf" value="<?= escape_html($_SESSION['csrf']) ?>">
<input type="hidden" name="site" value="<?= escape_html($site) ?>">
<input type="hidden" name="ticket" value="<?= escape_html($number) ?>">
<input type="hidden" name="revision" value="<?= (int) $ticket['revision'] ?>">
<label for="operator-ref">经办人工号（必填）</label><input id="operator-ref" name="operator_ref" maxlength="64" required>
<label for="evidence-ref">核验记录或跟进记录编号（必填）</label>
<input id="evidence-ref" name="evidence_ref" maxlength="96" required aria-describedby="ref-help">
<small id="ref-help">编号仅用字母、数字、点、冒号、横线和下划线。内部凭据另行保管，申请人看不到这两个编号。</small>
<?php if (!$result): ?>
<label for="reply">给申请人的回复（跟进或结案时必填）</label>
<textarea id="reply" name="reply" rows="3" maxlength="500" aria-describedby="reply-help"></textarea>
<small id="reply-help">凭查询凭证即可查看。不得填写邀请码、交易流水、账号或其他个人资料。账号求助需另行核实本人身份。</small>
<?php endif; ?>
<?php if ($result || isset($actions['start']) || isset($actions['recover']) || isset($actions['void_uncreated'])): ?>
<fieldset><legend><?= $result ? '核对渠道结果' : '退款、取码或核销时填写' ?></legend>
<?php if (!$result): ?>
<p>提交申请不会划款。已使用的码转人工复核。先通过独立渠道核实购买人身份和支付记录，再核对下列信息。</p>
<label><input type="checkbox" name="verified_buyer" value="1"> 已核验购买人身份、凭据和交付联系方式</label>
<?php if (isset($actions['void_uncreated'])): ?>
<label><input type="checkbox" name="verified_uncreated" value="1"> 已取得渠道确认未建单且不会扣款的凭据并归档。仅超时、查无结果或网络错误不得核销。填写订单金额，流水留空。</label>
<?php else: ?>
<label><input type="checkbox" name="verified_undelivered" value="1"> 仅缺码时勾选。已查交付和使用记录，确认从未交付或使用，证据已归档。取码将补发，退款将生成并冻结补发码。无法确认时请选人工跟进。</label>
<?php endif; ?>
<?php endif; ?>
<label for="order-id">核实的本站订单号</label><input id="order-id" name="order_id" maxlength="64" <?= $result ? 'required' : '' ?>>
<label for="provider">原支付渠道</label>
<select id="provider" name="provider" <?= $result ? 'required' : '' ?>>
<option value="">请选择</option><option value="wechat">微信</option><option value="alipay">支付宝</option><option value="local">本地模拟，无真实交易</option>
</select>
<label for="amount">订单全额（元，保留两位小数）</label>
<input id="amount" name="amount" inputmode="decimal" maxlength="11" <?= $result ? 'required' : '' ?>>
<label for="trade-id">原支付交易流水（模拟或未建单留空）</label><input id="trade-id" name="trade_id" maxlength="64">
<?php if ($result): ?>
<label for="refund-ref">核对退款申请号（必填）</label><input id="refund-ref" name="refund_ref" maxlength="32" required>
<label for="result-ref">渠道退款流水或失败结果编号（成功或失败时必填）</label><input id="result-ref" name="result_ref" maxlength="96">
<?php endif; ?>
<label><input type="checkbox" name="verified_channel" value="1" <?= $result ? 'required' : '' ?>> 已核对本站渠道账单、金额<?= $result ? '、退款申请号与本次结果' : '和原交易状态' ?></label>
</fieldset>
<?php endif; ?>
<label for="action">处理方式（必选）</label>
<select name="action" id="action" required><option value="">请选择</option>
<?php foreach ($actions as $key => $label): ?><option value="<?= escape_html($key) ?>"><?= escape_html($label) ?></option><?php endforeach; ?>
</select>
<button type="submit">确认处理并记录进度</button></form>
