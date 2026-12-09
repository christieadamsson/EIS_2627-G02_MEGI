<?php
// API - GET /backend/api/pricing/rates.php     NO login needed (the prices are public, like on any shop)
// The current rates of spec §5 - shown in the client's price preview and filled into the admin form.
// Answers {success:true, pricing:{fee_base, rate_km, rate_kg, updated_at, updated_by}}
// The server ALWAYS recalculates the real price itself (OrderService); this is only for showing it.
require_once __DIR__ . '/_common.php';

requireMethod('GET');
handle('rates', fn (PricingService $pricing) => $pricing->current());
