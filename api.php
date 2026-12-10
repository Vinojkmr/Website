<?php
// CORS & JSON Headers for React Web / Mobile App Integration
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require 'db.php';

// Load live settings from settings.json (synced with admin.php)
$default_cfg = [
    'ac_name'         => 'VK Crackers',
    'ac_no'           => '000000000000',
    'ac_type'         => 'Current',
    'bank_name'       => 'Indian Overseas Bank',
    'ifsc'            => 'IOBA0000000',
    'upi'             => 'vkcrackers@upi',
    'email'           => $EMAIL ?? 'sales@vkcrackers.in',
    'address'         => $ADDRESS ?? 'Sivakasi Main Road, Sivakasi, Tamil Nadu - 626189',
    'discount_pct'    => 80,
    'min_order'       => (isset($MIN_ORDER) ? (int)$MIN_ORDER : 3000),
    'disabled_ids'    => [],
    'banner_interval' => 4,
    'banners'         => []
];

$loaded_cfg    = file_exists('settings.json') ? json_decode(file_get_contents('settings.json'), true) : [];
$cfg           = is_array($loaded_cfg) ? array_merge($default_cfg, $loaded_cfg) : $default_cfg;
$DISC_PCT      = (float)$cfg['discount_pct'];
$MIN_ORDER_CFG = (int)$cfg['min_order'];
$disabled_list = isset($cfg['disabled_ids']) && is_array($cfg['disabled_ids'])
    ? array_map('intval', $cfg['disabled_ids'])
    : [];

// Resolve route from ?route=... OR clean URL path (/api/catalog, /api/orders, etc.)
$route = trim((string)($_GET['route'] ?? ''), '/');
if ($route === '') {
    $uri_path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    if (preg_match('#/api/(.+)$#', $uri_path, $m)) {
        $route = trim($m[1], '/');
    }
}

// Helper: Map PHP DB category names to React App CrackerCategory union types
function map_app_category(string $db_cat): string {
    $c = strtolower(trim($db_cat));
    if (strpos($c, 'sparkler') !== false) return 'Sparklers';
    if (strpos($c, 'chakkar') !== false) return 'Ground Chakkars';
    if (strpos($c, 'flower') !== false || strpos($c, 'fountain') !== false) return 'Flower Pots';
    if (strpos($c, 'rocket') !== false || strpos($c, 'aerial') !== false || strpos($c, 'shot') !== false) return 'Rockets & Aerials';
    if (strpos($c, 'sound') !== false || strpos($c, 'bomb') !== false || strpos($c, 'garland') !== false || strpos($c, 'bijili') !== false) return 'Sound Crackers';
    if (strpos($c, 'combo') !== false || strpos($c, 'gift') !== false) return 'Family Gift Boxes';
    return 'Novelties & Fountains';
}

function map_image_key(string $app_cat): string {
    switch ($app_cat) {
        case 'Rockets & Aerials': return 'skyshots';
        case 'Sound Crackers':    return 'garlands';
        case 'Family Gift Boxes': return 'giftbox';
        default:                  return 'sparklers';
    }
}

function map_sound_profile(string $app_cat): string {
    switch ($app_cat) {
        case 'Sound Crackers':    return 'High Decibel';
        case 'Rockets & Aerials': return 'Moderate Pop';
        case 'Sparklers':
        case 'Flower Pots':       return 'Silent / Visual';
        default:                  return 'Low Crackling';
    }
}

function parse_pack_size(string $name): string {
    if (preg_match('/\(([^)]+)\)/', $name, $m)) {
        return trim($m[1]);
    }
    return '1 Box';
}

// Helper: Format DB product row into React CrackerProduct interface
function format_cracker_product(array $row, float $disc_pct, array $disabled_list): array {
    $id      = (int)$row['id'];
    $mrp     = (int)$row['mrp'];
    $price   = $disc_pct > 0 ? (int)round($mrp - ($mrp * $disc_pct / 100)) : (int)$row['price'];
    $app_cat = map_app_category((string)$row['cat']);
    $is_off  = in_array($id, $disabled_list, true);

    return [
        'id'                   => (string)$id,
        'code'                 => 'VK-' . str_pad((string)$id, 3, '0', STR_PAD_LEFT),
        'name'                 => (string)$row['name'],
        'category'             => $app_cat,
        'packSize'             => parse_pack_size((string)$row['name']),
        'mrp'                  => $mrp,
        'price'                => $price,
        'stockStatus'          => $is_off ? 'Out of Stock' : 'In Stock',
        'stockQuantity'        => $is_off ? 0 : 100,
        'soundProfile'         => map_sound_profile($app_cat),
        'ageMinimum'           => ($app_cat === 'Sound Crackers' || $app_cat === 'Rockets & Aerials') ? 16 : 8,
        'safetyDistanceMeters' => ($app_cat === 'Rockets & Aerials') ? 12 : 3,
        'description'          => 'Direct Sivakasi factory-grade ' . $row['name'] . ' (' . $row['cat'] . ') with ' . $disc_pct . '% factory discount.',
        'highlights'           => [
            'Sivakasi Direct Factory Rate (' . $disc_pct . '% OFF)',
            'PESO Green Cracker Compliant',
            'Moisture-Sealed Festive Packing'
        ],
        'imageKey'             => map_image_key($app_cat),
        'featured'             => (strtolower((string)($row['tag'] ?? '')) === 'featured')
    ];
}

// Helper: Map PHP order status to React OrderStatus
function map_app_order_status(string $db_status): string {
    switch (trim($db_status)) {
        case 'Delivered':  return 'Delivered';
        case 'Dispatched': return 'Dispatched';
        case 'Packed':     return 'Packing at Sivakasi';
        case 'Cancelled':  return 'Cancelled';
        default:           return 'Confirmed';
    }
}

// Helper: Convert MySQL orders row into React OrderRecord
function format_order_record(array $ord, array $prod_lookup): array {
    $items_text = (string)($ord['items_text'] ?? '');
    $lines      = explode("\n", trim($items_text));
    $items      = [];
    $mrp_total  = 0;
    $subtotal   = 0;
    $packing    = 0;
    $promo_code = null;
    $promo_disc = 0;

    foreach ($lines as $line) {
        $line = trim($line);
        if (preg_match('/^\d+\.\s*(.+?)\s*x\s*(\d+)\s*=\s*₹([\d.]+)/i', $line, $m)) {
            $name      = trim($m[1]);
            $qty       = (int)$m[2];
            $line_tot  = (float)$m[3];
            $unit_p    = $qty > 0 ? round($line_tot / $qty) : $line_tot;
            $matched   = $prod_lookup[strtolower($name)] ?? null;
            $prod_id   = $matched ? (string)$matched['id'] : 'item-' . (count($items) + 1);
            $code      = $matched ? 'VK-' . str_pad((string)$matched['id'], 3, '0', STR_PAD_LEFT) : 'VK-ITEM';
            $cat       = $matched ? map_app_category((string)$matched['cat']) : 'Novelties & Fountains';
            $mrp_unit  = $matched ? (int)$matched['mrp'] : $unit_p;

            $mrp_total += ($mrp_unit * $qty);
            $subtotal  += $line_tot;

            $items[] = [
                'productId' => $prod_id,
                'code'      => $code,
                'name'      => $name,
                'category'  => $cat,
                'packSize'  => parse_pack_size($name),
                'mrp'       => $mrp_unit,
                'unitPrice' => $unit_p,
                'quantity'  => $qty,
                'lineTotal' => $line_tot
            ];
        } elseif (preg_match('/^Packing Charges.*?:\s*\+?₹([\d.]+)/i', $line, $pm)) {
            $packing = (float)$pm[1];
        } elseif (preg_match('/^Promo\s*\(([^)]+)\):\s*-₹([\d.]+)/i', $line, $prm)) {
            $promo_code = trim($prm[1]);
            $promo_disc = (float)$prm[2];
        }
    }

    $grand_total = (float)$ord['total_amount'];
    if ($subtotal <= 0) {
        $subtotal  = max(0, $grand_total - $packing + $promo_disc);
        $mrp_total = $subtotal;
    }

    $created_iso = !empty($ord['created_at'])
        ? date('c', strtotime((string)$ord['created_at']))
        : date('c');

    return [
        'orderId'       => (string)$ord['order_code'],
        'createdAt'     => $created_iso,
        'customerName'  => (string)$ord['cust_name'],
        'phone'         => (string)$ord['cust_phone'],
        'email'         => '',
        'address'       => (string)$ord['cust_city'],
        'city'          => (string)$ord['cust_city'],
        'state'         => 'Tamil Nadu',
        'pincode'       => '626123',
        'deliveryMode'  => 'Lorry Transport Hub',
        'paymentMethod' => 'UPI on Dispatch',
        'notes'         => (string)($ord['tracking_info'] ?? ''),
        'items'         => $items,
        'mrpTotal'      => $mrp_total,
        'subtotal'      => $subtotal,
        'savings'       => max(0, ($mrp_total - $subtotal) + $promo_disc),
        'promoCode'     => $promo_code,
        'promoDiscount' => $promo_disc,
        'packingFee'    => $packing,
        'grandTotal'    => $grand_total,
        'status'        => map_app_order_status((string)$ord['status'])
    ];
}

// =========================================================================
// ROUTE 1: GET /api/catalog
// =========================================================================
if ($route === 'catalog' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $products = [];
    $res = $conn->query("SELECT * FROM products ORDER BY cat, id");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $products[] = format_cracker_product($row, $DISC_PCT, $disabled_list);
        }
    }
    echo json_encode(['products' => $products]);
    exit;
}

// =========================================================================
// ROUTE 2: GET /api/settings
// =========================================================================
if ($route === 'settings' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $first_banner = $cfg['banners'][0] ?? [];
    $banner_msg   = str_replace(
        ['{DISC}', '{MIN}'],
        [(string)$DISC_PCT, number_format($MIN_ORDER_CFG)],
        (string)($first_banner['title'] ?? "Flat {$DISC_PCT}% Sivakasi Factory Discount on Orders above ₹{$MIN_ORDER_CFG}")
    );

    echo json_encode([
        'settings' => [
            'storeName'       => $SHOP_NAME ?? 'VK Crackers',
            'headerLogoUrl'   => '/images/header-title.png',
            'headerNavLabels' => [
                'catalog'    => 'Catalog',
                'priceList'  => 'Price List',
                'giftBoxes'  => 'Gift Boxes',
                'trackOrder' => 'Track Order',
                'storeAdmin' => 'Store Admin'
            ],
            'promoBanner' => [
                'enabled'         => true,
                'label'           => 'Factory Offer',
                'message'         => $banner_msg,
                'promoCode'       => 'VK' . (int)$DISC_PCT,
                'discountPercent' => 0,
                'minOrderAmount'  => $MIN_ORDER_CFG,
                'theme'           => 'crimson',
                'updatedAt'       => '2026-11-01T00:00:00.000Z'
            ],
            'footerTagline'     => 'Direct-from-factory Sivakasi pyrotechnics store serving family celebrations, community events, and festive bulk orders.',
            'depotTitle'        => 'Sivakasi Dispatch Depot',
            'depotAddressLine1' => (string)$cfg['address'],
            'depotAddressLine2' => 'Tamil Nadu, India',
            'depotHours'        => 'Dispatch Hours: 09:00 – 20:00 IST',
            'safetyAdvisory'    => 'Safety Advisory: Fireworks are sold strictly to buyers aged 18+. Follow open-ground clearance guidelines and supervise children.',
            'copyrightNotice'   => ($SHOP_NAME ?? 'VK Crackers') . ', Sivakasi'
        ]
    ]);
    exit;
}

// =========================================================================
// ROUTE 3: GET /api/reviews
// =========================================================================
if ($route === 'reviews' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['summaries' => new stdClass()]);
    exit;
}

// =========================================================================
// ROUTE 4: GET /api/admin/session & POST /api/admin/login / logout
// =========================================================================
if ($route === 'admin/session') {
    echo json_encode([
        'authenticated'           => false,
        'usingDefaultCredentials' => (($ADMIN_PASS ?? '') === 'vk1234')
    ]);
    exit;
}

if ($route === 'admin/login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $pass  = (string)($input['password'] ?? '');
    if (($ADMIN_PASS ?? '') !== '' && hash_equals((string)$ADMIN_PASS, $pass)) {
        echo json_encode([
            'token'    => hash('sha256', $ADMIN_PASS . date('Y-m-d')),
            'username' => 'Admin'
        ]);
    } else {
        http_response_code(401);
        echo json_encode(['error' => 'Invalid admin password.']);
    }
    exit;
}

if ($route === 'admin/logout') {
    echo json_encode(['ok' => true]);
    exit;
}

// =========================================================================
// ROUTE 5: GET /api/orders?q=... (Track Order)
// =========================================================================
if ($route === 'orders' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $q      = trim((string)($_GET['q'] ?? ''));
    $clean  = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $q));
    $digits = preg_replace('/[^0-9]/', '', $q);

    $prod_lookup = [];
    $pres = $conn->query("SELECT * FROM products");
    if ($pres) {
        while ($pr = $pres->fetch_assoc()) {
            $prod_lookup[strtolower(trim((string)$pr['name']))] = $pr;
        }
    }

    $orders = [];
    if (strlen($digits) >= 6) {
        $like = '%' . $digits;
        $stmt = $conn->prepare("SELECT * FROM orders WHERE cust_phone = ? OR cust_phone LIKE ? ORDER BY id DESC LIMIT 20");
        if ($stmt) {
            $stmt->bind_param("ss", $digits, $like);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $orders[] = format_order_record($row, $prod_lookup);
            }
            $stmt->close();
        }
    } elseif (strlen($clean) >= 4) {
        $stmt = $conn->prepare("SELECT * FROM orders WHERE order_code = ? ORDER BY id DESC LIMIT 5");
        if ($stmt) {
            $stmt->bind_param("s", $clean);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $orders[] = format_order_record($row, $prod_lookup);
            }
            $stmt->close();
        }
    }

    echo json_encode(['orders' => $orders]);
    exit;
}

// =========================================================================
// ROUTE 6: POST /api/orders (Create New Order from React App)
// =========================================================================
if ($route === 'orders' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON request body.']);
        exit;
    }

    $cust_name     = trim((string)($input['customerName'] ?? ''));
    $phone         = preg_replace('/[^0-9]/', '', trim((string)($input['phone'] ?? '')));
    $email         = trim((string)($input['email'] ?? ''));
    $address       = trim((string)($input['address'] ?? ''));
    $city          = trim((string)($input['city'] ?? ''));
    $state         = trim((string)($input['state'] ?? 'Tamil Nadu'));
    $pincode       = trim((string)($input['pincode'] ?? ''));
    $delivery_mode = trim((string)($input['deliveryMode'] ?? 'Lorry Transport Hub'));
    $payment_mode  = trim((string)($input['paymentMethod'] ?? 'UPI on Dispatch'));
    $notes         = trim((string)($input['notes'] ?? ''));
    $promo_code    = trim((string)($input['promoCode'] ?? ''));
    $req_items     = is_array($input['items'] ?? null) ? $input['items'] : [];

    if ($cust_name === '' || strlen($phone) < 10 || $city === '' || empty($req_items)) {
        http_response_code(400);
        echo json_encode(['error' => 'Please enter your full name, 10-digit mobile number, city, and at least one item.']);
        exit;
    }

    // Load DB products keyed by ID
    $db_products = [];
    $pres = $conn->query("SELECT * FROM products ORDER BY cat, id");
    if ($pres) {
        while ($pr = $pres->fetch_assoc()) {
            $db_products[(string)$pr['id']] = $pr;
        }
    }

    $items_summary = "";
    $line_items    = [];
    $mrp_total     = 0;
    $subtotal      = 0;
    $idx           = 1;

    foreach ($req_items as $item) {
        $pid = (string)($item['productId'] ?? '');
        $qty = max(0, min(200, (int)($item['quantity'] ?? 0)));
        if ($qty <= 0 || !isset($db_products[$pid])) {
            continue;
        }
        $p        = $db_products[$pid];
        $mrp      = (int)$p['mrp'];
        $rate     = $DISC_PCT > 0 ? (int)round($mrp - ($mrp * $DISC_PCT / 100)) : (int)$p['price'];
        $line_tot = $rate * $qty;
        $app_cat  = map_app_category((string)$p['cat']);

        $mrp_total += ($mrp * $qty);
        $subtotal  += $line_tot;

        $items_summary .= "{$idx}. {$p['name']} x {$qty} = ₹{$line_tot}\n";
        $line_items[] = [
            'productId' => $pid,
            'code'      => 'VK-' . str_pad($pid, 3, '0', STR_PAD_LEFT),
            'name'      => (string)$p['name'],
            'category'  => $app_cat,
            'packSize'  => parse_pack_size((string)$p['name']),
            'mrp'       => $mrp,
            'unitPrice' => $rate,
            'quantity'  => $qty,
            'lineTotal' => $line_tot
        ];
        $idx++;
    }

    if (empty($line_items)) {
        http_response_code(400);
        echo json_encode(['error' => 'Selected products are no longer available. Please refresh the catalog.']);
        exit;
    }

    $packing_fee = ($subtotal === 0 || $delivery_mode === 'Sivakasi Factory Pickup' || $subtotal >= 3500) ? 0 : 120;
    $grand_total = (int)round($subtotal + $packing_fee);

    if ($packing_fee > 0) {
        $items_summary .= "Packing Charges: +₹" . number_format($packing_fee, 2, '.', '') . "\n";
    }

    // Generate sequential order ID matching website format
    $yr         = date("y");
    $max_res    = $conn->query("SELECT COALESCE(MAX(id), 0) AS max_id FROM orders");
    $next_num   = ($max_res && ($r = $max_res->fetch_assoc())) ? ((int)$r['max_id'] + 1) : 1;
    $order_code = "VK" . $yr . str_pad((string)$next_num, 4, '0', STR_PAD_LEFT);

    $full_location = trim("{$address}, {$city}, {$state} - {$pincode}", " ,-");
    $track_note    = "App Order ({$delivery_mode} | {$payment_mode})" . ($notes !== '' ? " - {$notes}" : "");

    $stmt = $conn->prepare("INSERT INTO orders (order_code, cust_name, cust_phone, cust_city, items_text, total_amount, status, tracking_info) VALUES (?, ?, ?, ?, ?, ?, 'Pending Confirmation', ?)");
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['error' => 'Database error while creating order.']);
        exit;
    }

    $stmt->bind_param("sssssis", $order_code, $cust_name, $phone, $full_location, $items_summary, $grand_total, $track_note);
    $stmt->execute();
    $stmt->close();

    echo json_encode([
        'order' => [
            'orderId'       => $order_code,
            'createdAt'     => date('c'),
            'customerName'  => $cust_name,
            'phone'         => $phone,
            'email'         => $email,
            'address'       => $address,
            'city'          => $city,
            'state'         => $state,
            'pincode'       => $pincode,
            'deliveryMode'  => $delivery_mode,
            'paymentMethod' => $payment_mode,
            'notes'         => $notes,
            'items'         => $line_items,
            'mrpTotal'      => $mrp_total,
            'subtotal'      => $subtotal,
            'savings'       => max(0, $mrp_total - $subtotal),
            'promoCode'     => $promo_code !== '' ? $promo_code : null,
            'promoDiscount' => 0,
            'packingFee'    => $packing_fee,
            'grandTotal'    => $grand_total,
            'status'        => 'Confirmed'
        ]
    ]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'API endpoint not found: ' . $route]);
?>
