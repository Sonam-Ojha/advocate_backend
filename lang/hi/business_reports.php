<?php

// Phase 17 group D2: revenue dashboard, subscription metrics and scheduled business reports (docs/SCHEDULED_REPORTS.md).
return [
    'types' => [
        'revenue' => 'राजस्व',
        'subscriptions' => 'सदस्यता मेट्रिक्स',
        'user_growth' => 'उपयोगकर्ता वृद्धि',
        'payment_failures' => 'विफल भुगतान',
        'upcoming_expiries' => 'आगामी समाप्ति',
        'ai_usage' => 'AI उपयोग और लागत',
        'referrals' => 'रेफ़रल प्रदर्शन',
        'expenses' => 'व्यावसायिक खर्च',
        'feature_usage' => 'फ़ीचर उपयोग',
    ],
    'frequencies' => [
        'daily' => 'प्रतिदिन',
        'weekly' => 'साप्ताहिक',
        'monthly' => 'मासिक',
        'custom' => 'चुने हुए दिन',
    ],
    'formats' => [
        'csv' => 'CSV',
        'pdf' => 'PDF',
    ],
    'channels' => [
        'in_app' => 'कंसोल में',
        'email' => 'कंसोल में और ईमेल से',
    ],
    'run_statuses' => [
        'queued' => 'कतार में',
        'running' => 'तैयार हो रही है',
        'completed' => 'तैयार',
        'failed' => 'विफल',
        'unavailable' => 'डेटा स्रोत उपलब्ध नहीं',
    ],
    'reasons' => [
        'source_not_built' => 'इस रिपोर्ट का डेटा अभी उपलब्ध नहीं है।',
        'generation_failed' => 'रिपोर्ट तैयार नहीं हो सकी। दोबारा चलाकर देखें।',
        'no_paid_subscribers_at_start' => 'अवधि की शुरुआत में कोई सशुल्क सदस्य नहीं था।',
        'no_paid_subscribers' => 'कोई सशुल्क सदस्य नहीं है।',
        'no_advocates' => 'कोई अधिवक्ता पंजीकृत नहीं है।',
        'less_than_3_months_history' => 'तीन महीने से कम का भुगतान इतिहास।',
        'no_churn_observed' => 'इस अवधि में कोई सदस्य नहीं छूटा, इसलिए आजीवन मूल्य का अनुमान नहीं लगाया जा सकता।',
        'no_trials_started' => 'इस अवधि में कोई ट्रायल शुरू नहीं हुआ।',
        'no_registrations' => 'इस अवधि में कोई अधिवक्ता पंजीकृत नहीं हुआ।',
    ],
    'labels' => [
        'test_data' => 'परीक्षण / सैंडबॉक्स भुगतान (राजस्व नहीं)',
        'estimated' => 'अनुमानित',
        'insufficient_data' => 'पर्याप्त डेटा नहीं',
    ],
    'errors' => [
        'archived' => 'यह रिपोर्ट शेड्यूल संग्रहीत है।',
        'permission_not_held' => 'आपको इस रिपोर्ट के डेटा तक पहुँच नहीं है।',
        'recipients_not_allowed' => 'हर प्राप्तकर्ता इस रिपोर्ट तक पहुँच वाला सक्रिय एडमिन होना चाहिए।',
        'unknown_metrics' => 'इस रिपोर्ट के लिए अज्ञात कॉलम: :metrics।',
        'custom_needs_days' => 'कम से कम एक सप्ताह का दिन या महीने की तिथि चुनें।',
        'monthly_one_day' => 'मासिक रिपोर्ट महीने की एक तिथि को चलती है।',
        'run_exists' => 'यह अवधि पहले ही तैयार की जा चुकी है।',
        'file_not_ready' => 'रिपोर्ट फ़ाइल तैयार नहीं है।',
        'future_period' => 'अवधि भविष्य में समाप्त नहीं हो सकती।',
        'period_too_long' => 'अवधि अधिकतम :days दिन की हो सकती है।',
    ],
];
