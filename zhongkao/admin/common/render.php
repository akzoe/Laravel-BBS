<?php
if (!defined('ADMIN_INIT')) {
    die('Access denied');
}

/**
 * 渲染管理后台分页
 * @param int $total 总记录数
 * @param int $current_page 当前页码
 * @param int $per_page 每页记录数
 * @param array $params 额外参数
 * @return string HTML
 */
function renderAdminPagination($total, $current_page = 1, $per_page = 20, $params = []) {
    $total_pages = ceil($total / $per_page);
    
    if ($total_pages <= 1) {
        return '';
    }
    
    $current_page = max(1, min($current_page, $total_pages));
    
    // 构建基础 URL
    $base_params = $_GET;
    unset($base_params['page_num']);
    $base_params = array_merge($base_params, $params);
    $base_url = '?' . http_build_query($base_params);
    $base_url .= (strpos($base_url, '?') === false ? '?' : '&');
    
    $html = '<div class="admin-pagination">';
    $html .= '<div class="pagination-info">显示 ' . (($current_page - 1) * $per_page + 1) . '-' . min($current_page * $per_page, $total) . '，共 ' . $total . ' 条</div>';
    $html .= '<div class="pagination-buttons">';
    
    // 上一页
    if ($current_page > 1) {
        $html .= '<a href="' . $base_url . 'page_num=' . ($current_page - 1) . '" class="page-btn">‹ 上一页</a>';
    } else {
        $html .= '<span class="page-btn disabled">‹ 上一页</span>';
    }
    
    // 页码
    $start = max(1, $current_page - 2);
    $end = min($total_pages, $current_page + 2);
    
    if ($start > 1) {
        $html .= '<a href="' . $base_url . 'page_num=1" class="page-btn">1</a>';
        if ($start > 2) {
            $html .= '<span class="page-btn disabled">...</span>';
        }
    }
    
    for ($i = $start; $i <= $end; $i++) {
        if ($i == $current_page) {
            $html .= '<span class="page-btn active">' . $i . '</span>';
        } else {
            $html .= '<a href="' . $base_url . 'page_num=' . $i . '" class="page-btn">' . $i . '</a>';
        }
    }
    
    if ($end < $total_pages) {
        if ($end < $total_pages - 1) {
            $html .= '<span class="page-btn disabled">...</span>';
        }
        $html .= '<a href="' . $base_url . 'page_num=' . $total_pages . '" class="page-btn">' . $total_pages . '</a>';
    }
    
    // 下一页
    if ($current_page < $total_pages) {
        $html .= '<a href="' . $base_url . 'page_num=' . ($current_page + 1) . '" class="page-btn">下一页 ›</a>';
    } else {
        $html .= '<span class="page-btn disabled">下一页 ›</span>';
    }
    
    $html .= '</div>';
    $html .= '</div>';
    
    return $html;
}

/**
 * 渲染状态徽章
 * @param string $status 状态
 * @param array $config 配置
 * @return string HTML
 */
function renderStatusBadge($status, $config = []) {
    $default_config = [
        'active' => ['text' => '正常', 'class' => 'badge-success'],
        'normal' => ['text' => '正常', 'class' => 'badge-success'],
        'banned' => ['text' => '已封禁', 'class' => 'badge-danger'],
        'pending' => ['text' => '待审核', 'class' => 'badge-warning'],
        'reviewing' => ['text' => '审核中', 'class' => 'badge-warning'],
        'rejected' => ['text' => '已拒绝', 'class' => 'badge-danger'],
        'deleted' => ['text' => '已删除', 'class' => 'badge-secondary'],
        'paid' => ['text' => '已支付', 'class' => 'badge-success'],
        'unpaid' => ['text' => '未支付', 'class' => 'badge-warning'],
        'refunded' => ['text' => '已退款', 'class' => 'badge-info'],
        'used' => ['text' => '已使用', 'class' => 'badge-secondary'],
        'cancelled' => ['text' => '已取消', 'class' => 'badge-secondary'],
        'failed' => ['text' => '支付失败', 'class' => 'badge-danger'],
        'refund_pending' => ['text' => '退款中', 'class' => 'badge-warning'],
        'refund_hold' => ['text' => '退款冻结', 'class' => 'badge-warning'],
        'revoked' => ['text' => '已作废', 'class' => 'badge-danger'],
    ];
    
    $config = array_merge($default_config, $config);
    
    if (!isset($config[$status])) {
        return '<span class="badge badge-secondary">' . safeOutput($status) . '</span>';
    }
    
    return '<span class="badge ' . $config[$status]['class'] . '">' . $config[$status]['text'] . '</span>';
}

/**
 * 渲染操作按钮组
 * @param array $buttons 按钮配置
 * @return string HTML
 */
function renderActionButtons($buttons) {
    $html = '<div class="action-buttons">';
    
    foreach ($buttons as $button) {
        $class = $button['class'] ?? 'btn-secondary';
        $icon = isset($button['icon']) ? '<i class="' . $button['icon'] . '"></i> ' : '';
        $onclick = isset($button['onclick']) ? ' onclick="' . htmlspecialchars($button['onclick']) . '"' : '';
        $disabled = !empty($button['disabled']) ? ' disabled' : '';
        $title = isset($button['title']) ? ' title="' . htmlspecialchars($button['title']) . '"' : '';
        
        if (isset($button['href'])) {
            $html .= '<a href="' . htmlspecialchars($button['href']) . '" class="btn ' . $class . '"' . $title . $disabled . '>';
            $html .= $icon . $button['text'];
            $html .= '</a>';
        } else {
            $html .= '<button type="button" class="btn ' . $class . '"' . $onclick . $title . $disabled . '>';
            $html .= $icon . $button['text'];
            $html .= '</button>';
        }
    }
    
    $html .= '</div>';
    
    return $html;
}

/**
 * 渲染数据表格
 * @param array $columns 列配置
 * @param array $data 数据
 * @param array $options 选项
 * @return string HTML
 */
function renderDataTable($columns, $data, $options = []) {
    $html = '<div class="table-responsive">';
    $html .= '<table class="data-table">';
    
    // 表头
    $html .= '<thead><tr>';
    
    if (!empty($options['checkbox'])) {
        $html .= '<th width="40"><input type="checkbox" id="selectAll"></th>';
    }
    
    foreach ($columns as $column) {
        $width = isset($column['width']) ? ' width="' . $column['width'] . '"' : '';
        $html .= '<th' . $width . '>' . $column['label'] . '</th>';
    }
    
    if (!empty($options['actions'])) {
        $html .= '<th width="120">操作</th>';
    }
    
    $html .= '</tr></thead>';
    
    // 表体
    $html .= '<tbody>';
    
    if (empty($data)) {
        $colspan = count($columns) + (isset($options['checkbox']) ? 1 : 0) + (isset($options['actions']) ? 1 : 0);
        $html .= '<tr><td colspan="' . $colspan . '" class="text-center text-muted">暂无数据</td></tr>';
    } else {
        foreach ($data as $row) {
            $html .= '<tr>';
            
            if (!empty($options['checkbox'])) {
                $id = $row['id'] ?? '';
                $html .= '<td><input type="checkbox" name="ids[]" value="' . $id . '" class="row-checkbox"></td>';
            }
            
            foreach ($columns as $column) {
                $value = $row[$column['key']] ?? '';
                
                if (isset($column['render'])) {
                    $value = $column['render']($value, $row);
                } else {
                    $value = safeOutput($value);
                }
                
                $html .= '<td>' . $value . '</td>';
            }
            
            if (!empty($options['actions'])) {
                $html .= '<td>';
                if (is_callable($options['actions'])) {
                    $html .= $options['actions']($row);
                }
                $html .= '</td>';
            }
            
            $html .= '</tr>';
        }
    }
    
    $html .= '</tbody>';
    $html .= '</table>';
    $html .= '</div>';
    
    return $html;
}

/**
 * 渲染搜索表单
 * @param array $fields 字段配置
 * @param array $values 当前值
 * @return string HTML
 */
function renderSearchForm($fields, $values = []) {
    $html = '<form method="GET" class="search-form">';
    
    // 保留原有参数
    foreach ($_GET as $key => $value) {
        if (!in_array($key, array_keys($fields)) && $key !== 'page_num') {
            $html .= '<input type="hidden" name="' . htmlspecialchars($key) . '" value="' . htmlspecialchars($value) . '">';
        }
    }
    
    foreach ($fields as $name => $field) {
        $type = $field['type'] ?? 'text';
        $label = $field['label'] ?? '';
        $value = $values[$name] ?? ($_GET[$name] ?? '');
        
        $html .= '<div class="form-group">';
        
        if ($label) {
            $html .= '<label>' . $label . '</label>';
        }
        
        if ($type === 'select') {
            $html .= '<select name="' . htmlspecialchars($name) . '" class="form-control">';
            $html .= '<option value="">全部</option>';
            foreach ($field['options'] as $opt_value => $opt_label) {
                $selected = ($value == $opt_value) ? ' selected' : '';
                $html .= '<option value="' . htmlspecialchars($opt_value) . '"' . $selected . '>' . htmlspecialchars($opt_label) . '</option>';
            }
            $html .= '</select>';
        } else {
            $placeholder = $field['placeholder'] ?? '';
            $html .= '<input type="' . $type . '" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars($value) . '" placeholder="' . htmlspecialchars($placeholder) . '" class="form-control">';
        }
        
        $html .= '</div>';
    }
    
    $html .= '<div class="form-group">';
    $html .= '<button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> 搜索</button>';
    // 重置时只保留 page 参数，清除所有搜索参数和页码
    $reset_url = '?';
    if (isset($_GET['page'])) {
        $reset_url .= 'page=' . urlencode($_GET['page']);
    }
    $html .= '<a href="' . $reset_url . '" class="btn btn-secondary"><i class="fas fa-redo"></i> 重置</a>';
    $html .= '</div>';
    
    $html .= '</form>';
    
    return $html;
}
