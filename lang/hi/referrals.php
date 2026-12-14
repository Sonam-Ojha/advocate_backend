<?php

// Phase 17 group C: प्लेटफ़ॉर्म रेफ़रल और गैर-नकद पुरस्कार। कुंजियाँ lang/en/referrals.php जैसी ही रहें।
return [
    'messages' => [
        'settings_saved' => 'रेफ़रल कार्यक्रम की सेटिंग सहेजी गई।',
        'campaign_saved' => 'रेफ़रल अभियान सहेजा गया।',
        'reward_revoked' => 'पुरस्कार वापस लिया गया।',
    ],
    'errors' => [
        'value_required' => 'शून्य से अधिक पुरस्कार मान दर्ज करें।',
        'percent_range' => 'प्रतिशत छूट 1 से 100 के बीच होनी चाहिए।',
        'feature_key' => 'ऐसी सुविधा चुनें जिसे हर उपयोगकर्ता के लिए चालू किया जा सके।',
        'campaign_dates' => 'अभियान शुरू होने के बाद ही समाप्त होना चाहिए।',
        'range_too_long' => 'तिथि सीमा बहुत लंबी है।',
        'reward_not_revocable' => 'केवल लंबित या दिया गया पुरस्कार ही वापस लिया जा सकता है।',
    ],
    'statuses' => [
        'registered' => 'पंजीकृत',
        'qualified' => 'योग्य',
        'rewarded' => 'पुरस्कृत',
        'rejected' => 'पात्र नहीं',
    ],
    'reward_types' => [
        'discount_coupon' => 'सदस्यता छूट कूपन',
        'extra_days' => 'सदस्यता के अतिरिक्त दिन',
        'extra_ai' => 'अतिरिक्त AI अनुरोध',
        'feature_access' => 'सुविधा तक पहुँच',
    ],
    'reward_statuses' => [
        'pending' => 'लंबित',
        'granted' => 'दिया गया',
        'expired' => 'समाप्त',
        'revoked' => 'वापस लिया गया',
    ],
    'qualification_rules' => [
        'verified_phone_and_cases' => 'सत्यापित मोबाइल नंबर और बनाए गए मामले',
        'first_payment' => 'सदस्यता का पहला सफल भुगतान',
    ],
    'rejection_reasons' => [
        'self_referral' => 'अपना ही खाता',
        'same_phone' => 'रेफ़र करने वाले जैसा ही मोबाइल नंबर',
        'same_email' => 'रेफ़र करने वाले जैसा ही ईमेल',
        'phone_already_referred' => 'मोबाइल नंबर पहले ही रेफ़र हो चुका है',
        'phone_used_before' => 'मोबाइल नंबर किसी पुराने खाते में उपयोग हुआ है',
        'role_not_eligible' => 'खाते का प्रकार पात्र नहीं है',
        'referrer_limit' => 'रेफ़र करने वाले की पुरस्कार सीमा पूरी हो गई',
        'campaign_limit' => 'अभियान की पुरस्कार सीमा पूरी हो गई',
    ],
    'pending_reasons' => [
        'no_subscription' => 'अधिवक्ता की सदस्यता या ट्रायल शुरू होने पर दिया जाएगा',
        'subscription_not_extendable' => 'सदस्यता को उसकी वर्तमान स्थिति में बढ़ाया नहीं जा सकता',
        'feature_unavailable' => 'इस सुविधा को हर उपयोगकर्ता के लिए चालू नहीं किया जा सकता',
        'feature_override_exists' => 'इस खाते के लिए यह सुविधा पहले से एक एडमिन सेटिंग से नियंत्रित है',
        'coupon_service_unavailable' => 'कूपन अभी जारी नहीं किए जा सकते',
    ],
];
