<?php
if (!defined('MVP_INIT')) {
    http_response_code(404);
    exit;
}
$remaining = max(0, strtotime($order['expires_at'] . ' UTC') - time());
?>
<p style="text-align:center"><a id="view-order" href="<?php echo safeOutput(live_checkout_return_url($orderId)); ?>">查看原订单和付款结果</a></p>
<script>
    const paymentDeadline = Date.now() + <?php echo $remaining * 1000; ?>;
    const orderLink = document.getElementById('view-order');
    const paymentStatus = document.getElementById('status-text');
    const countdown = document.getElementById('countdown');
    let openingOrder = false;

    function openOrder() {
        if (openingOrder) return;
        openingOrder = true;
        document.querySelector('.qr-card')?.remove();
        document.getElementById('pay-button')?.remove();
        paymentStatus.textContent = '正在查询原订单，请勿重复付款。';
        window.location.replace(orderLink.href);
    }

    function updateDeadline() {
        const seconds = Math.max(0, Math.ceil((paymentDeadline - Date.now()) / 1000));
        countdown.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
        if (!seconds) openOrder();
        if (!openingOrder) setTimeout(updateDeadline, 1000);
    }

    async function checkPayment() {
        if (openingOrder) return;
        try {
            const response = await fetch('orderquery_pure.php?out_trade_no=<?php echo rawurlencode($orderId); ?>', {cache: 'no-store'});
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (result.code !== 1) return openOrder();
        } catch {
            paymentStatus.textContent = '暂时查不到付款结果，稍后自动再查。请勿重复付款。';
        }
        setTimeout(checkPayment, 3000);
    }

    updateDeadline();
    setTimeout(checkPayment, 3000);
</script>
