<?php
defined('MVP_INIT') || exit;
?>
<style>
#knowledge { color:#183443; font: 15px/1.6 system-ui,sans-serif; margin:1rem 0; }
#knowledge .kb-bar {display:flex;align-items:center;flex-wrap:wrap;gap:.6rem;margin:.8rem 0}
#knowledge :is(input,select,textarea,button) {font:inherit;max-width:100%;box-sizing:border-box;padding:.45rem .75rem;border:1px solid #9aafb8;border-radius:5px;background:white;color:inherit}
#knowledge button {cursor:pointer;color:#124f60;font-weight:600;min-height:40px}
#knowledge button:is(:hover,[aria-pressed=true],.primary) {color:white;background:#124f60;border-color:#124f60}
#knowledge button.danger {color:#93291a;background:#fff5f3;border-color:#e5b2aa}
#knowledge button:disabled {opacity:.5;cursor:default}
#knowledge :focus-visible {outline:3px solid #cb7400;outline-offset:2px}
#knowledge h2 {font-size:1.4rem;margin:0}
#knowledge h3 {font-size:1.1rem}
#knowledge .kb-panel {background:white;border:1px solid #cbd7dd;border-radius:8px;padding:1rem;overflow-wrap:anywhere}
#knowledge .kb-row {display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.35fr) auto;gap:.8rem;align-items:center;padding:.85rem 0;border-bottom:1px solid #dee6e9}
#knowledge .kb-row:last-child {border-bottom:0}
#knowledge .kb-row span {color:#496271;white-space:pre-wrap}
#knowledge form label {display:block;font-weight:600;margin:0 0 1rem}
#knowledge form :is(input,textarea,select) {width:100%;display:block;font-weight:400;margin-top:.25rem}
#knowledge textarea {resize:vertical}
#knowledge .kb-status {color:#116445;white-space:pre-line}
#knowledge .kb-status[role=alert] {color:#922719;background:#fff0ef;padding:.6rem}
#knowledge .kb-actions {display:flex;flex-wrap:wrap;gap:.4rem}
@media (max-width:660px) {#knowledge .kb-row{grid-template-columns:1fr;gap:.25rem}#knowledge .kb-bar>*{min-width:0}}
</style>
<section id="knowledge" data-root="<?= htmlspecialchars($knowledgeBase, ENT_QUOTES, 'UTF-8') ?>">
    <div class="kb-bar"><h2>知识库管理</h2><span id="kb-site"></span></div>
    <nav class="kb-bar" aria-label="知识库管理">
        <button type="button" data-tab="settings">知识库设置</button>
        <button type="button" data-tab="categories">栏目管理</button>
        <button type="button" data-tab="threads">内容管理</button>
    </nav>
    <div class="kb-status" role="status">正在读取…</div>
    <div class="kb-panel"></div>
    <noscript>请启用 JavaScript 后管理知识库。</noscript>
</section>
<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
<?php readfile(__DIR__ . '/panel.js'); ?>
</script>
