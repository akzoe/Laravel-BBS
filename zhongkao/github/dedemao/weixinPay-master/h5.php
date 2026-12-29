<?php

header('Content-type:text/html; charset=UTF-8');

// 微信 H5 支付使用已淘汰的 V2 协议，本通道关闭，恢复前须完成 V3 迁移。
http_response_code(404);
exit('该支付方式暂未开放。');
