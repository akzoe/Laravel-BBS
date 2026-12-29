<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

// ============================================================================
// 渲染函数 (Render Functions)
// ============================================================================

/**
 * 渲染状态徽章
 * @param string $status 状态
 * @return string HTML
 */
function renderInviteStatus($status) {
    $badges = [
        'active' => '<span class="badge badge-success">未使用</span>',
        'inconsistent' => '<span class="badge badge-warning">待核对</span>',
        'used' => '<span class="badge badge-secondary">已使用</span>',
        'refund_hold' => '<span class="badge badge-warning">退款冻结</span>',
        'revoked' => '<span class="badge badge-danger">已作废</span>',
    ];

    return $badges[$status] ?? '<span class="badge badge-warning">' . safeOutput((string) $status) . '</span>';
}

/**
 * 渲染统计卡片
 * @param array $stats 统计数据
 * @return string HTML
 */
function renderInviteStatsCards($stats) {
    $cards = [
        [
            'bg' => 'primary',
            'icon' => 'fa-ticket-alt',
            'value' => number_format($stats['total']),
            'label' => '总邀请码'
        ],
        [
            'bg' => 'success',
            'icon' => 'fa-check-circle',
            'value' => number_format($stats['unused']),
            'label' => '未使用'
        ],
        [
            'bg' => 'info',
            'icon' => 'fa-user-check',
            'value' => number_format($stats['used']),
            'label' => '已使用'
        ],
        [
            'bg' => 'warning',
            'icon' => 'fa-users',
            'value' => number_format($stats['unique_users']),
            'label' => '使用用户数'
        ]
    ];
    
    $html = '<div class="row mb-4">';
    
    foreach ($cards as $card) {
        $html .= '
        <div class="col-md-3">
            <div class="card bg-' . $card['bg'] . ' text-white">
                <div class="card-body">
                    <div class="d-flex align-items-center">
                        <i class="fas ' . $card['icon'] . ' fa-2x me-3"></i>
                        <div>
                            <div class="fs-4 fw-bold">' . $card['value'] . '</div>
                            <div class="small">' . $card['label'] . '</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>';
    }
    
    $html .= '</div>';
    
    return $html;
}

/**
 * 渲染搜索表单
 * @param array $filters 当前筛选值
 * @return string HTML
 */
function renderInviteSearchForm($filters) {
    ob_start();
    ?>
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0">
                <i class="fas fa-search"></i> 搜索筛选
            </h5>
        </div>
        <div class="card-body">
            <form method="GET" class="row g-3" aria-label="搜索邀请码">
                <input type="hidden" name="page" value="invites">
                
                <div class="col-md-3">
                    <label class="form-label" for="invite-search_code">邀请码</label>
                    <input type="text" id="invite-search_code" name="search_code" class="form-control"
                           placeholder="输入邀请码..." value="<?php echo safeOutput($filters['search_code']); ?>">
                </div>
                
                <div class="col-md-3">
                    <label class="form-label" for="invite-search_user">使用者</label>
                    <input type="text" id="invite-search_user" name="search_user" class="form-control"
                           placeholder="输入用户名..." value="<?php echo safeOutput($filters['search_user']); ?>">
                </div>
                
                <div class="col-md-2">
                    <label class="form-label" for="invite-status">状态</label>
                    <select id="invite-status" name="status" class="form-select">
                        <?php foreach (getInviteStatusOptions() as $value => $label): ?>
                            <option value="<?php echo safeOutput($value); ?>" <?php echo $filters['filter_status'] === $value ? 'selected' : ''; ?>>
                                <?php echo safeOutput($label); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="col-md-2">
                    <label class="form-label" for="invite-date_from">开始日期</label>
                    <input type="date" id="invite-date_from" name="date_from" class="form-control"
                           value="<?php echo safeOutput($filters['date_from']); ?>">
                </div>
                
                <div class="col-md-2">
                    <label class="form-label" for="invite-date_to">结束日期</label>
                    <input type="date" id="invite-date_to" name="date_to" class="form-control"
                           value="<?php echo safeOutput($filters['date_to']); ?>">
                </div>
                
                <div class="col-12">
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-search"></i> 搜索
                    </button>
                    <a href="?page=invites" class="btn btn-secondary">
                        <i class="fas fa-times"></i> 清空
                    </a>
                </div>
            </form>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * 渲染邀请码表格行
 * @param array $invite 邀请码数据
 * @return string HTML
 */
function renderInviteTableRow($invite) {
    $canDelete = $invite['status'] === 'active' && $invite['order_id'] === null;
    ob_start();
    ?>
    <tr>
        <td>
            <?php if ($canDelete): ?>
            <input type="checkbox" name="ids[]" value="<?php echo $invite['id']; ?>"
                   class="invite-checkbox" aria-label="选择第 <?= (int)$invite['id'] ?> 号邀请码" onchange="InviteManager.updateBatchButton()">
            <?php endif; ?>
        </td>
        <td><?php echo $invite['id']; ?></td>
        <td>
            <code class="text-primary"><?php echo safeOutput($invite['code']); ?></code>
            <button type="button" class="btn btn-sm btn-outline-secondary ms-2"
                    aria-label="复制第 <?= (int)$invite['id'] ?> 号邀请码" data-code="<?= safeOutput($invite['code']) ?>"
                    onclick="InviteManager.copyCode(this.dataset.code)"
                    title="复制邀请码">
                <i class="fas fa-copy" aria-hidden="true"></i>
            </button>
        </td>
        <td><?php echo renderInviteStatus($invite['status']); ?></td>
        <td><?php echo $invite['used_by'] ? safeOutput($invite['used_by']) : '<span class="text-muted">-</span>'; ?></td>
        <td>
            <span title="<?php echo date('Y-m-d H:i:s', strtotime($invite['created_at'])); ?>">
                <?php echo date('m-d H:i', strtotime($invite['created_at'])); ?>
            </span>
        </td>
        <td>
            <?php if ($invite['used_at']): ?>
            <span title="<?php echo date('Y-m-d H:i:s', strtotime($invite['used_at'])); ?>">
                <?php echo date('m-d H:i', strtotime($invite['used_at'])); ?>
            </span>
            <?php else: ?>
            <span class="text-muted">-</span>
            <?php endif; ?>
        </td>
        <td>
            <?php if ($canDelete): ?>
            <button type="button" class="btn btn-sm btn-outline-danger"
                    aria-label="删除第 <?= (int)$invite['id'] ?> 号邀请码" data-code="<?= safeOutput($invite['code']) ?>"
                    onclick="InviteManager.deleteInvite(<?= (int)$invite['id'] ?>, this.dataset.code, this)"
                    title="删除">
                <i class="fas fa-trash" aria-hidden="true"></i>
            </button>
            <?php else: ?>
            <span class="text-muted">-</span>
            <?php endif; ?>
        </td>
    </tr>
    <?php
    return ob_get_clean();
}

/**
 * 渲染邀请码表格
 * @param array $invites 邀请码列表
 * @param int $total 总数
 * @param int $page_num 当前页
 * @param int $per_page 每页数量
 * @return string HTML
 */
function renderInviteTable($invites, $total, $page_num, $per_page) {
    ob_start();
    ?>
    <div class="card">
        <div class="card-header">
            <div class="d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">
                    <i class="fas fa-list"></i> 邀请码列表 
                    <span class="badge badge-secondary"><?php echo number_format($total); ?></span>
                </h5>
                <div class="btn-group">
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="InviteManager.batchDelete()"
                            disabled id="batchDeleteBtn">
                        <i class="fas fa-trash" aria-hidden="true"></i> 批量删除<span id="selectedCount"></span>
                    </button>
                </div>
            </div>
        </div>
        
        <div class="card-body">
            <form id="batchForm" method="POST" aria-label="批量删除邀请码">
                <?php echo adminCSRFField(); ?>
                <input type="hidden" name="action" value="batch_delete_invite_codes">
                
                <div class="table-responsive">
                    <table class="table table-striped table-hover">
                        <thead>
                            <tr>
                                <th width="40">
                                    <input type="checkbox" id="selectAll" aria-label="选择本页所有可删除的邀请码" onchange="InviteManager.toggleSelectAll()">
                                </th>
                                <th width="60">ID</th>
                                <th>邀请码</th>
                                <th>状态</th>
                                <th>使用者</th>
                                <th>创建时间</th>
                                <th>使用时间</th>
                                <th width="120">操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($invites)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-4 text-muted">
                                    <i class="fas fa-inbox fa-3x mb-3"></i><br>
                                    没有找到符合条件的邀请码
                                </td>
                            </tr>
                            <?php else: ?>
                            <?php foreach ($invites as $invite): ?>
                                <?php echo renderInviteTableRow($invite); ?>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
        
        <?php if ($total > $per_page): ?>
        <div class="card-footer">
            <?php echo renderAdminPagination($total, $page_num, $per_page); ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * 渲染生成邀请码模态框
 * @return string HTML
 */
function renderGenerateModal() {
    ob_start();
    ?>
    <div class="modal fade" id="generateModal" tabindex="-1" aria-labelledby="generateTitle">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="generateTitle">生成邀请码</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
                </div>
                <div class="modal-body">
                    <form id="generateForm" aria-labelledby="generateTitle">
                        <div id="generateError" role="alert" class="text-danger"></div>
                        <div class="mb-3">
                            <label class="form-label" for="generateCount">生成数量</label>
                            <input type="number" id="generateCount" class="form-control" 
                                   min="1" max="100" value="10" required>
                            <div class="form-text">一次最多生成100个邀请码</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="generateNote">备注说明（可选）</label>
                            <textarea id="generateNote" class="form-control" rows="3" 
                                      placeholder="为这批邀请码添加说明..."></textarea>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">取消</button>
                    <button id="generateSubmit" type="submit" form="generateForm" class="btn btn-primary">
                        <i class="fas fa-plus"></i> 生成
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}
