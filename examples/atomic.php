<?php

/**
 * noneDB - Atomic Writes and Rules Example
 *
 * Counters, upserts, a job queue, several writes at once, unique values, a schema, expiring records,
 * aggregates and cursors. Each write reads and writes its records under one lock of the database, so
 * processes running the same code at the same time never lose an update or insert a duplicate.
 */

require __DIR__ . '/_bootstrap.php';
$db = exampleDb();
freshDatabases($db, 'counters', 'visitors', 'jobs', 'accounts', 'sessions', 'orders');

echo "=== noneDB Atomic Writes and Rules Example ===\n\n";

// -----------------------------------------
// 1. Counters
// -----------------------------------------
echo "1. Counters:\n";
$db->insert("counters", ["page" => "home", "views" => 0]);
for ($i = 0; $i < 5; $i++) {
    $db->increment("counters", ["page" => "home"], "views");
}
$db->decrement("counters", ["page" => "home"], "views", 2);
echo "   home views: " . $db->first("counters", ["page" => "home"])['views'] . "\n";           // 3
$result = $db->increment("counters", ["page" => "about"], "views");
echo "   a page without a record: n = " . $result['n'] . " (use an upsert to create it)\n";

// -----------------------------------------
// 2. Update operators and upserts
// -----------------------------------------
echo "\n2. Update operators and upserts:\n";
foreach (["mia@example.com", "leo@example.com", "mia@example.com"] as $email) {
    $result = $db->update("visitors", [
        ["email" => $email],
        ["setOnInsert" => ["firstSeen" => "2026-11-26"], "inc" => ["visits" => 1], "addToSet" => ["pages" => "home"]],
    ], ["upsert" => true]);
    echo "   $email: " . (isset($result['upserted']) ? "inserted as key " . $result['upserted'] : "updated") . "\n";
}
$mia = $db->first("visitors", ["email" => "mia@example.com"]);
echo "   mia: visits " . $mia['visits'] . ", pages " . implode(", ", $mia['pages']) . "\n";        // 2, home
$db->update("visitors", [["email" => "mia@example.com"], ["push" => ["pages" => ['$each' => ["shop", "cart"], '$slice' => -2]]]]);
echo "   mia's last two pages: " . implode(", ", $db->first("visitors", ["email" => "mia@example.com"])['pages']) . "\n";
$result = $db->update("visitors", [["email" => "mia@example.com"], ["inc" => ["email" => 1]]]);
echo "   a refused write changes nothing: " . $result['error'] . "\n";

// -----------------------------------------
// 3. A job queue
// -----------------------------------------
echo "\n3. A job queue:\n";
$db->insert("jobs", [
    ["task" => "send mail", "state" => "new", "priority" => 1],
    ["task" => "build report", "state" => "new", "priority" => 5],
    ["task" => "resize images", "state" => "new", "priority" => 3],
]);
// Each worker takes the most urgent new job; no two workers ever get the same one
while ($job = $db->query("jobs")->where(["state" => "new"])->sort("priority", "desc")
    ->findOneAndUpdate(["set" => ["state" => "running"]], ["return" => "after"])) {
    echo "   working on: " . $job['task'] . "\n";
    $db->update("jobs", [["key" => $job['key']], ["set" => ["state" => "done"]]]);
}
$done = $db->query("jobs")->where(["state" => "done"])->findOneAndDelete();
echo "   removed a finished job: " . $done['task'] . "; jobs left: " . $db->count("jobs", 0) . "\n";

// -----------------------------------------
// 4. Several writes at once
// -----------------------------------------
echo "\n4. bulkWrite:\n";
$result = $db->bulkWrite("jobs", [
    ["insert", [["task" => "backup", "state" => "new", "priority" => 2]]],
    ["update", ["task" => "backup"], ["set" => ["priority" => 9]]],
    ["delete", ["state" => "done"]],
]);
echo "   results: " . json_encode($result['results']) . "\n";
$result = $db->bulkWrite("jobs", [
    ["insert", [["task" => "another"]]],
    ["update", ["task" => "backup"], ["inc" => ["task" => 1]]],   // refused: all of it is undone
]);
echo "   refused at entry " . $result['op'] . ": " . $result['error'] . "; tasks: "
    . implode(", ", array_column($db->find("jobs", 0), 'task')) . "\n";

// -----------------------------------------
// 5. Rules: unique values and a schema
// -----------------------------------------
echo "\n5. Rules:\n";
$db->setRules("accounts", [
    "unique" => ["email"],
    "schema" => [
        "required" => ["email"],
        "fields" => [
            "email" => ["type" => "string", "pattern" => '^[^@\s]+@[^@\s]+$'],
            "age" => ["type" => ["int", "null"], "min" => 0, "max" => 150],
            "role" => ["enum" => ["admin", "user"]],
        ],
    ],
]);
foreach ([
    ["email" => "ada@example.com", "age" => 36, "role" => "admin"],
    ["email" => "ada@example.com"],
    ["email" => "not an e-mail"],
    ["email" => "can@example.com", "age" => 200],
    ["email" => "can@example.com", "role" => "owner"],
    ["email" => "can@example.com", "age" => null],
] as $account) {
    $result = $db->insert("accounts", $account);
    echo "   " . json_encode($account) . ": " . (isset($result['error']) ? $result['error'] : "inserted") . "\n";
}

// -----------------------------------------
// 6. Expiring records
// -----------------------------------------
echo "\n6. Expiring records:\n";
$db->setRules("sessions", ["ttl" => ["field" => "lastSeen", "seconds" => 3600]]);  // an hour after lastSeen
$db->insert("sessions", [
    ["user" => "ada", "lastSeen" => time()],
    ["user" => "can", "lastSeen" => time() - 7200],   // two hours ago: expired
]);
echo "   sessions after the insert: " . implode(", ", array_column($db->find("sessions", 0), 'user'))
    . " (the write purged what had expired)\n";
echo "   purgeExpired(): " . json_encode($db->purgeExpired("sessions")) . "\n";

// -----------------------------------------
// 7. Aggregates and cursors
// -----------------------------------------
echo "\n7. Aggregates and cursors:\n";
$orders = [];
foreach (["Izmir" => [120, 45.5], "Ankara" => [80], "Istanbul" => [200, 30, 10.25]] as $city => $amounts) {
    foreach ($amounts as $amount) {
        $orders[] = ["city" => $city, "amount" => $amount, "customer" => ["tier" => $amount > 100 ? "gold" : "basic"]];
    }
}
$db->insert("orders", $orders);
foreach ($db->query("orders")->groupBy("city")->sort("revenue", "desc")
    ->aggregate(["orders" => "count", "revenue" => "sum:amount", "largest" => "max:amount"]) as $row) {
    echo "   " . $row['city'] . ": orders " . $row['orders'] . ", revenue " . $row['revenue'] . ", largest " . $row['largest'] . "\n";
}
echo "   gold customers: " . $db->count("orders", ["customer.tier" => "gold"]) . "\n";
$seen = 0;
foreach ($db->query("orders")->where(["amount" => ['$lt' => 100]])->cursor(2) as $key => $order) {
    $seen++;   // no lock is held here: writing to "orders" would be fine
}
echo "   orders under 100, read two at a time: $seen\n";

echo "\n=== Done ===\n";
