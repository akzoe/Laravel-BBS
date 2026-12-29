/**
 * MVP论坛系统 - 通用JavaScript函数
 * 传统过程式编程 - 客户端脚本
 */

// 页面加载完成后执行
document.addEventListener('DOMContentLoaded', function() {
    // 初始化页面
    initializePage();
    
    // 绑定通用事件
    bindCommonEvents();
    
    // 页面加载动画
    fadeInPage();
});

/**
 * 初始化页面
 */
function initializePage() {
    // 设置当前时间
    updateCurrentTime();
    
    // 初始化工具提示
    initializeTooltips();
    
    // 初始化表单验证
    initializeFormValidation();
    
    // 初始化复制功能
    initializeCopyButtons();
}

/**
 * 绑定通用事件
 */
function bindCommonEvents() {
    // 确认删除按钮
    const deleteButtons = document.querySelectorAll('[data-confirm]');
    deleteButtons.forEach(button => {
        button.addEventListener('click', function(e) {
            const message = this.getAttribute('data-confirm') || '确定要执行此操作吗？';
            if (!confirm(message)) {
                e.preventDefault();
                return false;
            }
        });
    });
    
    // 自动隐藏提示信息
    const alerts = document.querySelectorAll('.alert[data-auto-hide]');
    alerts.forEach(alert => {
        const delay = parseInt(alert.getAttribute('data-auto-hide')) || 5000;
        setTimeout(() => {
            fadeOut(alert);
        }, delay);
    });
    
    // 返回顶部按钮
    const backToTop = document.getElementById('backToTop');
    if (backToTop) {
        window.addEventListener('scroll', function() {
            if (window.pageYOffset > 300) {
                backToTop.style.display = 'block';
            } else {
                backToTop.style.display = 'none';
            }
        });
        
        backToTop.addEventListener('click', function() {
            scrollToTop();
        });
    }
}

/**
 * 页面淡入动画
 */
function fadeInPage() {
    document.body.style.opacity = '0';
    document.body.style.transition = 'opacity 0.3s ease';
    
    setTimeout(() => {
        document.body.style.opacity = '1';
    }, 100);
}

/**
 * 元素淡出动画
 */
function fadeOut(element) {
    element.style.transition = 'opacity 0.3s ease';
    element.style.opacity = '0';
    
    setTimeout(() => {
        element.style.display = 'none';
    }, 300);
}

/**
 * 更新当前时间
 */
function updateCurrentTime() {
    const timeElements = document.querySelectorAll('[data-time="current"]');
    timeElements.forEach(element => {
        const now = new Date();
        element.textContent = now.toLocaleString('zh-CN');
    });
}

/**
 * 初始化工具提示
 */
function initializeTooltips() {
    const tooltipElements = document.querySelectorAll('[data-tooltip]');
    tooltipElements.forEach(element => {
        element.addEventListener('mouseenter', showTooltip);
        element.addEventListener('mouseleave', hideTooltip);
    });
}

/**
 * 显示工具提示
 */
function showTooltip(e) {
    const text = e.target.getAttribute('data-tooltip');
    if (!text) return;
    
    const tooltip = document.createElement('div');
    tooltip.className = 'tooltip';
    tooltip.textContent = text;
    tooltip.style.cssText = `
        position: absolute;
        background: #333;
        color: white;
        padding: 8px 12px;
        border-radius: 4px;
        font-size: 14px;
        white-space: nowrap;
        z-index: 9999;
        pointer-events: none;
        opacity: 0;
        transition: opacity 0.3s;
    `;
    
    document.body.appendChild(tooltip);
    
    const rect = e.target.getBoundingClientRect();
    tooltip.style.left = rect.left + (rect.width / 2) - (tooltip.offsetWidth / 2) + 'px';
    tooltip.style.top = rect.top - tooltip.offsetHeight - 8 + 'px';
    
    setTimeout(() => {
        tooltip.style.opacity = '1';
    }, 10);
    
    e.target._tooltip = tooltip;
}

/**
 * 隐藏工具提示
 */
function hideTooltip(e) {
    const tooltip = e.target._tooltip;
    if (tooltip) {
        tooltip.style.opacity = '0';
        setTimeout(() => {
            if (tooltip.parentNode) {
                tooltip.parentNode.removeChild(tooltip);
            }
        }, 300);
        delete e.target._tooltip;
    }
}

/**
 * 初始化表单验证
 */
function initializeFormValidation() {
    const forms = document.querySelectorAll('form[data-validate]');
    forms.forEach(form => {
        form.addEventListener('submit', function(e) {
            if (!validateForm(this)) {
                e.preventDefault();
                return false;
            }
        });
    });
}

/**
 * 表单验证
 */
function validateForm(form) {
    let isValid = true;
    const inputs = form.querySelectorAll('input[required], textarea[required], select[required]');
    
    inputs.forEach(input => {
        if (!input.value.trim()) {
            showFieldError(input, '此字段为必填项');
            isValid = false;
        } else {
            clearFieldError(input);
        }
        
        // 邮箱验证
        if (input.type === 'email' && input.value) {
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (!emailRegex.test(input.value)) {
                showFieldError(input, '请输入有效的邮箱地址');
                isValid = false;
            }
        }
        
        // 密码确认验证
        if (input.name === 'confirm_password') {
            const password = form.querySelector('input[name="password"]');
            if (password && input.value !== password.value) {
                showFieldError(input, '两次输入的密码不一致');
                isValid = false;
            }
        }
    });
    
    return isValid;
}

/**
 * 显示字段错误
 */
function showFieldError(input, message) {
    clearFieldError(input);
    
    input.style.borderColor = '#dc3545';
    
    const error = document.createElement('div');
    error.className = 'field-error';
    error.textContent = message;
    error.style.cssText = `
        color: #dc3545;
        font-size: 14px;
        margin-top: 5px;
    `;
    
    input.parentNode.appendChild(error);
}

/**
 * 清除字段错误
 */
function clearFieldError(input) {
    input.style.borderColor = '';
    
    const error = input.parentNode.querySelector('.field-error');
    if (error) {
        error.remove();
    }
}

/**
 * 初始化复制按钮
 */
function initializeCopyButtons() {
    const copyButtons = document.querySelectorAll('[data-copy]');
    copyButtons.forEach(button => {
        button.addEventListener('click', function() {
            const target = this.getAttribute('data-copy');
            const element = document.querySelector(target) || document.getElementById(target);
            
            if (element) {
                copyToClipboard(element.textContent || element.value);
                showMessage('已复制到剪贴板', 'success');
            }
        });
    });
}

/**
 * 复制到剪贴板
 */
function copyToClipboard(text) {
    if (navigator.clipboard) {
        navigator.clipboard.writeText(text);
    } else {
        // 兼容旧浏览器
        const textArea = document.createElement('textarea');
        textArea.value = text;
        textArea.style.position = 'fixed';
        textArea.style.opacity = '0';
        document.body.appendChild(textArea);
        textArea.select();
        document.execCommand('copy');
        document.body.removeChild(textArea);
    }
}

/**
 * 显示消息提示
 */
function showMessage(message, type = 'info', duration = 3000) {
    const messageDiv = document.createElement('div');
    messageDiv.className = `message message-${type}`;
    messageDiv.textContent = message;
    messageDiv.style.cssText = `
        position: fixed;
        top: 20px;
        right: 20px;
        padding: 15px 20px;
        border-radius: 8px;
        color: white;
        font-weight: 600;
        z-index: 9999;
        opacity: 0;
        transform: translateX(100%);
        transition: all 0.3s ease;
        max-width: 300px;
        word-wrap: break-word;
    `;
    
    // 设置背景色
    const colors = {
        success: '#28a745',
        error: '#dc3545',
        warning: '#ffc107',
        info: '#17a2b8'
    };
    messageDiv.style.background = colors[type] || colors.info;
    
    document.body.appendChild(messageDiv);
    
    // 显示动画
    setTimeout(() => {
        messageDiv.style.opacity = '1';
        messageDiv.style.transform = 'translateX(0)';
    }, 10);
    
    // 自动隐藏
    setTimeout(() => {
        messageDiv.style.opacity = '0';
        messageDiv.style.transform = 'translateX(100%)';
        setTimeout(() => {
            if (messageDiv.parentNode) {
                messageDiv.parentNode.removeChild(messageDiv);
            }
        }, 300);
    }, duration);
}

/**
 * 平滑滚动到顶部
 */
function scrollToTop() {
    const scrollStep = -window.scrollY / (500 / 15);
    const scrollInterval = setInterval(() => {
        if (window.scrollY !== 0) {
            window.scrollBy(0, scrollStep);
        } else {
            clearInterval(scrollInterval);
        }
    }, 15);
}

/**
 * 格式化数字
 */
function formatNumber(num) {
    return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

/**
 * 格式化文件大小
 */
function formatFileSize(bytes) {
    if (bytes === 0) return '0 Bytes';
    
    const k = 1024;
    const sizes = ['Bytes', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
}

/**
 * 防抖函数
 */
function debounce(func, wait) {
    let timeout;
    return function executedFunction(...args) {
        const later = () => {
            clearTimeout(timeout);
            func(...args);
        };
        clearTimeout(timeout);
        timeout = setTimeout(later, wait);
    };
}

/**
 * 节流函数
 */
function throttle(func, limit) {
    let inThrottle;
    return function() {
        const args = arguments;
        const context = this;
        if (!inThrottle) {
            func.apply(context, args);
            inThrottle = true;
            setTimeout(() => inThrottle = false, limit);
        }
    };
}

/**
 * 获取URL参数
 */
function getUrlParameter(name) {
    const urlParams = new URLSearchParams(window.location.search);
    return urlParams.get(name);
}

/**
 * 设置URL参数
 */
function setUrlParameter(name, value) {
    const url = new URL(window.location);
    url.searchParams.set(name, value);
    window.history.pushState({}, '', url);
}

/**
 * 移动端优化功能
 */

// 检测移动设备
function isMobileDevice() {
    return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
}

// 检测触摸设备
function isTouchDevice() {
    return 'ontouchstart' in window || navigator.maxTouchPoints > 0;
}

// 移动端初始化
function initializeMobile() {
    if (!isMobileDevice()) return;

    // 添加移动端类名
    document.body.classList.add('mobile-device');

    // 初始化触摸事件
    initializeTouchEvents();

    // 初始化移动端导航
    initializeMobileNavigation();

    // 初始化虚拟键盘处理
    initializeVirtualKeyboard();

    // 初始化滑动手势
    initializeSwipeGestures();
}

// 初始化触摸事件
function initializeTouchEvents() {
    // 为按钮添加触摸反馈
    const touchElements = document.querySelectorAll('.btn, .payment-btn, .thread-item');

    touchElements.forEach(element => {
        element.addEventListener('touchstart', function() {
            this.classList.add('touch-active');
        });

        element.addEventListener('touchend', function() {
            setTimeout(() => {
                this.classList.remove('touch-active');
            }, 150);
        });

        element.addEventListener('touchcancel', function() {
            this.classList.remove('touch-active');
        });
    });
}

// 初始化移动端导航
function initializeMobileNavigation() {
    const navbar = document.querySelector('.navbar');
    if (!navbar) return;

    // 添加粘性导航
    navbar.classList.add('navbar-sticky');

    // 创建移动端菜单按钮
    const menuButton = document.createElement('button');
    menuButton.className = 'mobile-menu-btn mobile-only';
    menuButton.innerHTML = '☰';
    menuButton.style.cssText = `
        background: none;
        border: none;
        font-size: 1.5rem;
        color: var(--primary-color);
        cursor: pointer;
        padding: 0.5rem;
    `;

    const navLinks = document.querySelector('.nav-links');
    if (navLinks) {
        navbar.insertBefore(menuButton, navLinks);

        // 切换菜单显示
        menuButton.addEventListener('click', function() {
            navLinks.classList.toggle('show');
            this.innerHTML = navLinks.classList.contains('show') ? '✕' : '☰';
        });

        // 点击链接后隐藏菜单
        navLinks.addEventListener('click', function(e) {
            if (e.target.tagName === 'A') {
                this.classList.remove('show');
                menuButton.innerHTML = '☰';
            }
        });
    }
}

// 初始化虚拟键盘处理
function initializeVirtualKeyboard() {
    const inputs = document.querySelectorAll('input, textarea');

    inputs.forEach(input => {
        input.addEventListener('focus', function() {
            // 延迟滚动到输入框
            setTimeout(() => {
                this.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }, 300);
        });
    });

    // 处理虚拟键盘显示/隐藏
    let initialViewportHeight = window.innerHeight;

    window.addEventListener('resize', function() {
        const currentHeight = window.innerHeight;
        const heightDifference = initialViewportHeight - currentHeight;

        if (heightDifference > 150) {
            // 虚拟键盘显示
            document.body.classList.add('keyboard-open');
        } else {
            // 虚拟键盘隐藏
            document.body.classList.remove('keyboard-open');
        }
    });
}

// 初始化滑动手势
function initializeSwipeGestures() {
    let startX, startY, startTime;

    document.addEventListener('touchstart', function(e) {
        const touch = e.touches[0];
        startX = touch.clientX;
        startY = touch.clientY;
        startTime = Date.now();
    });

    document.addEventListener('touchend', function(e) {
        if (!startX || !startY) return;

        const touch = e.changedTouches[0];
        const endX = touch.clientX;
        const endY = touch.clientY;
        const endTime = Date.now();

        const deltaX = endX - startX;
        const deltaY = endY - startY;
        const deltaTime = endTime - startTime;

        // 检测快速滑动
        if (deltaTime < 300 && Math.abs(deltaX) > 50 && Math.abs(deltaY) < 100) {
            if (deltaX > 0) {
                // 向右滑动
                handleSwipeRight();
            } else {
                // 向左滑动
                handleSwipeLeft();
            }
        }

        startX = startY = null;
    });
}

// 处理向右滑动
function handleSwipeRight() {
    // 可以添加返回上一页等功能
    console.log('向右滑动');
}

// 处理向左滑动
function handleSwipeLeft() {
    // 可以添加前进下一页等功能
    console.log('向左滑动');
}

// 移动端消息提示优化
function showMobileMessage(message, type = 'info', duration = 3000) {
    const messageDiv = document.createElement('div');
    messageDiv.className = `mobile-message mobile-message-${type}`;
    messageDiv.textContent = message;
    messageDiv.style.cssText = `
        position: fixed;
        top: 20px;
        left: 50%;
        transform: translateX(-50%);
        background: var(--${type === 'error' ? 'error' : type === 'success' ? 'success' : 'info'}-color);
        color: white;
        padding: 1rem 1.5rem;
        border-radius: var(--border-radius);
        z-index: 10000;
        max-width: 90%;
        text-align: center;
        box-shadow: var(--shadow-medium);
        animation: slideInDown 0.3s ease;
    `;

    document.body.appendChild(messageDiv);

    setTimeout(() => {
        messageDiv.style.animation = 'slideOutUp 0.3s ease';
        setTimeout(() => {
            document.body.removeChild(messageDiv);
        }, 300);
    }, duration);
}

// 在页面加载时初始化移动端功能
document.addEventListener('DOMContentLoaded', function() {
    initializeMobile();
});

// 导出函数供全局使用
window.MVP = {
    showMessage,
    copyToClipboard,
    formatNumber,
    formatFileSize,
    debounce,
    throttle,
    getUrlParameter,
    setUrlParameter,
    scrollToTop,
    isMobileDevice,
    isTouchDevice,
    showMobileMessage
};
