<?php

// Phase 19 (docs/PHASE_19_PLAN.md D1–D4): sessions and security alerts. Keys must match lang/en/security.php.
return [
    'errors' => [
        'not_yourself' => 'आप यह अपने ही खाते के लिए नहीं कर सकते।',
        'owner_protected' => 'ओनर एडमिन को कोई दूसरा एडमिन नहीं बदल सकता।',
        'session_ended' => 'यह सत्र समाप्त कर दिया गया है। कृपया फिर से साइन इन करें।',
        'session_not_found' => 'सत्र नहीं मिला।',
        'alert_not_found' => 'अलर्ट नहीं मिला।',
        'alert_not_open' => 'केवल खुले अलर्ट को स्वीकार किया जा सकता है।',
        'alert_resolved' => 'यह अलर्ट पहले ही हल हो चुका है।',
        'person_not_found' => 'खाता नहीं मिला।',
        'target_is_admin' => 'एडमिन खातों के सत्र एडमिन सत्र सूची में प्रबंधित होते हैं।',
    ],
    'messages' => [
        'session_ended' => 'सत्र समाप्त किया गया।',
        'alert_acknowledged' => 'अलर्ट स्वीकार किया गया।',
        'alert_resolved' => 'अलर्ट हल किया गया।',
    ],
];
