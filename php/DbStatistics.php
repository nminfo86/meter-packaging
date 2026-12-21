<?php
require_once "Database.php";
require_once "Config.php";
require_once "BarcodeFormat.php";



// ==========================================
// 1. ROUTAGE POUR L'AUTOCOMPLETION (MÉTHODE GET)
// ==========================================
if (isset($_GET['function']) && $_GET['function'] == "searchAutocomplete") {
    $term = isset($_GET['term']) ? trim($_GET['term']) : '';
    DbStatistics::searchAutocomplete($term);
    exit;
}

if (isset($_POST['function'])) {

    // --- ROUTAGE INTELLIGENT POUR LE TRACKING ---
    if ($_POST['function'] == "trackItem" && isset($_POST['identifier'])) {
        $identifier = trim($_POST['identifier']);
        
        // Détecter le type d'élément scanné via son préfixe
        if (strpos($identifier, 'BX-') === 0) {
            DbStatistics::trackBox($identifier);
        } else if (strpos($identifier, 'PL-') === 0) {
            DbStatistics::trackPalette($identifier);
        } else {
            DbStatistics::trackMeter($identifier);
        }
    }

    if ($_POST['function'] == "getSpecialList" && isset($_POST['listType'])) {
        DbStatistics::getSpecialList($_POST['listType']);
    }

// --- ROUTAGE POUR LES STATISTIQUES ---
    if ($_POST['function'] == "getStatistics") {
        DbStatistics::getStatistics($_POST);
    }
}
    

class DbStatistics {

    // 1. Rechercher un compteur spécifique
    static function trackMeter($barcode) {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("
            SELECT m.barcode, m.create_date as packing_date, m.status as meter_status, 
                   t.meter_type, 
                   b.box_number, b.status as box_status,
                   p.palette_number, p.status as palette_status
            FROM meter m
            JOIN meter_type t ON m.id_meter_type = t.id
            LEFT JOIN box b ON m.id_box = b.id
            LEFT JOIN palette p ON b.id_palette = p.id
            WHERE m.barcode = :barcode
        ");
        $stmt->execute([':barcode' => $barcode]);
        
        $meter = $stmt->fetch(PDO::FETCH_ASSOC);
        echo json_encode([
            "state" => "s",
            "item_type" => "meter",
            "data" => $meter === false ? null : $meter,
            "history" => self::getMeterHistory($barcode, self::detectCodeType($barcode, $conn))
        ]);
    }

    static function detectCodeType($barcode, $conn) {
        $stmt = $conn->query("SELECT meter_type, model_code FROM meter_type");
        while ($type = $stmt->fetch(PDO::FETCH_ASSOC)) {
            // History searches accept all production years; packing keeps its year limits.
            if (BarcodeFormat::validate($barcode, $type['meter_type'], $type['model_code'], false)['valid']) {
                return '1';
            }
        }
        return '0';
    }

    static function getMeterHistory($barcode, $codeType) {
        if (!function_exists('curl_init')) {
            error_log("MES API: PHP cURL extension is not available.");
            return ["state" => "error", "message" => "Historique MES indisponible : extension cURL non activée."];
        }

        $url = rtrim(Config::$mes_api_base_url, '/') . '/api/Currency/GetOperateMXData?' .
            http_build_query(['Barcode' => $barcode, 'CodeType' => $codeType]);
        $curl = curl_init($url);
        if ($curl === false) {
            error_log("MES API: unable to initialize cURL.");
            return ["state" => "error", "message" => "Impossible de préparer la requête MES."];
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json']
        ]);
        $body = curl_exec($curl);
        $httpStatus = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($body === false || $httpStatus !== 200) {
            error_log("MES API request failed (HTTP $httpStatus): $curlError");
            return ["state" => "error", "message" => "Impossible de récupérer l'historique MES."];
        }

        $result = json_decode($body, true);
        if (!is_array($result) || !isset($result['status'], $result['success'], $result['response']) ||
            $result['status'] !== 200 || !is_bool($result['success']) || !is_array($result['response']) ||
            (count($result['response']) > 0 && array_keys($result['response']) !== range(0, count($result['response']) - 1)) ||
            $result['success'] !== (count($result['response']) > 0)) {
            error_log("MES API returned an error or invalid response.");
            return ["state" => "error", "message" => "Le serveur MES a renvoyé une réponse invalide ou une erreur."];
        }

        foreach ($result['response'] as $record) {
            if (!is_array($record)) {
                error_log("MES API returned an invalid history record.");
                return ["state" => "error", "message" => "Le serveur MES a renvoyé une réponse invalide."];
            }
        }

        return ["state" => "s", "records" => $result['response']];
    }

    // 2. Rechercher un carton spécifique
    static function trackBox($box_number) {
        $conn = Database::getConnection();
        
        // Obtenir les infos du carton et de sa palette
        $stmtBox = $conn->prepare("
            SELECT b.id, b.box_number, b.status as box_status, b.create_date, 
                   p.palette_number, p.status as palette_status
            FROM box b
            LEFT JOIN palette p ON b.id_palette = p.id
            WHERE b.box_number = :box_number
        ");
        $stmtBox->execute([':box_number' => $box_number]);
        
        if ($stmtBox->rowCount() == 0) {
            echo json_encode(["state" => "f", "message" => "Enregistrement introuvable."]);
            return;
        }
        $boxInfo = $stmtBox->fetch(PDO::FETCH_ASSOC);

        // Obtenir les compteurs dans ce carton
        $stmtMeters = $conn->prepare("
            SELECT m.barcode, m.status, m.create_date, t.meter_type
            FROM meter m
            JOIN meter_type t ON m.id_meter_type = t.id
            WHERE m.id_box = :id_box
            ORDER BY m.id ASC
        ");
        $stmtMeters->execute([':id_box' => $boxInfo['id']]);
        $meters = $stmtMeters->fetchAll(PDO::FETCH_ASSOC);

        // Déduire le modèle à partir du premier compteur (si le carton n'est pas vide)
        $boxInfo['meter_type'] = count($meters) > 0 ? $meters[0]['meter_type'] : "Vide";

        echo json_encode(["state" => "s", "item_type" => "box", "info" => $boxInfo, "contents" => $meters]);
    }

    // 3. Rechercher une palette spécifique
    static function trackPalette($palette_number) {
        $conn = Database::getConnection();
        
        // Obtenir les infos de la palette
        $stmtPal = $conn->prepare("SELECT id, palette_number, status, create_date FROM palette WHERE palette_number = :palette_number");
        $stmtPal->execute([':palette_number' => $palette_number]);
        
        if ($stmtPal->rowCount() == 0) {
            echo json_encode(["state" => "f", "message" => "Enregistrement introuvable."]);
            return;
        }
        $palInfo = $stmtPal->fetch(PDO::FETCH_ASSOC);

        // Obtenir les cartons dans cette palette et compter leurs compteurs
        $stmtBoxes = $conn->prepare("
            SELECT b.box_number, b.status, b.create_date, 
                   (SELECT COUNT(*) FROM meter m WHERE m.id_box = b.id) as meter_count
            FROM box b
            WHERE b.id_palette = :id_palette
            ORDER BY b.box_number ASC
        ");
        $stmtBoxes->execute([':id_palette' => $palInfo['id']]);
        $boxes = $stmtBoxes->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(["state" => "s", "item_type" => "palette", "info" => $palInfo, "contents" => $boxes]);
    }

    // Listes Spéciales
    static function getSpecialList($listType) {
        $conn = Database::getConnection();
        
        if ($listType === 'metersWait') {
            $stmt = $conn->prepare("
                SELECT m.barcode, m.create_date, t.meter_type, b.box_number 
                FROM meter m 
                JOIN meter_type t ON m.id_meter_type = t.id 
                LEFT JOIN box b ON m.id_box = b.id 
                WHERE m.status = 'wait'
                ORDER BY m.create_date DESC
            ");
            $stmt->execute();
            echo json_encode(["state" => "s", "data" => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            return;
        }
        
        if ($listType === 'boxesOpen') {
            $stmt = $conn->prepare("
                SELECT b.box_number, b.create_date, p.palette_number 
                FROM box b 
                LEFT JOIN palette p ON b.id_palette = p.id 
                WHERE b.status = 'open'
                ORDER BY b.create_date DESC
            ");
            $stmt->execute();
            echo json_encode(["state" => "s", "data" => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            return;
        }

        if ($listType === 'palettesOpen') {
            $stmt = $conn->prepare("
                SELECT p.palette_number, p.create_date 
                FROM palette p 
                WHERE p.status = 'open'
                ORDER BY p.create_date DESC
            ");
            $stmt->execute();
            echo json_encode(["state" => "s", "data" => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            return;
        }

        echo json_encode(["state" => "f", "message" => "Type de liste invalide."]);
    }


    // Recherche globale pour l'autocomplétion
    static function searchAutocomplete($term) {
        $conn = Database::getConnection();
        $term = '%' . $term . '%';
        $results = [];

        // 1. Rechercher des compteurs
        $stmtM = $conn->prepare("SELECT barcode FROM meter WHERE barcode LIKE :term LIMIT 10");
        $stmtM->execute([':term' => $term]);
        while($row = $stmtM->fetch(PDO::FETCH_ASSOC)) {
            $results[] = ["label" => "<i class='fas fa-tachometer-alt'></i> " . $row['barcode'], "value" => $row['barcode']];
        }

        // 2. Rechercher des cartons
        $stmtB = $conn->prepare("SELECT box_number FROM box WHERE box_number LIKE :term LIMIT 5");
        $stmtB->execute([':term' => $term]);
        while($row = $stmtB->fetch(PDO::FETCH_ASSOC)) {
            $results[] = ["label" => "<i class='fas fa-box text-primary'></i> " . $row['box_number'], "value" => $row['box_number']];
        }

        // 3. Rechercher des palettes
        $stmtP = $conn->prepare("SELECT palette_number FROM palette WHERE palette_number LIKE :term LIMIT 5");
        $stmtP->execute([':term' => $term]);
        while($row = $stmtP->fetch(PDO::FETCH_ASSOC)) {
            $results[] = ["label" => "<i class='fas fa-pallet text-success'></i> " . $row['palette_number'], "value" => $row['palette_number']];
        }

        echo json_encode($results);
    }

    // 4. Récupérer les statistiques globales
    static function getStatistics($params) {
        $conn = Database::getConnection();
        
        // Paramètres de filtrage optionnels
        $id_meter_type = (isset($params['id_meter_type']) && $params['id_meter_type'] !== 'all') ? intval($params['id_meter_type']) : null;
        $start_date = !empty($params['start_date']) ? $params['start_date'] : null;
        $end_date = !empty($params['end_date']) ? $params['end_date'] : null;
        $start_hour = (isset($params['start_hour']) && $params['start_hour'] !== '') ? intval($params['start_hour']) : null;
        $end_hour = (isset($params['end_hour']) && $params['end_hour'] !== '') ? intval($params['end_hour']) : null;

        // Déterminer si on regroupe par heure ou par jour
        $isOneDayContext = ($start_date && $end_date && $start_date === $end_date) || (!$start_date && !$end_date);
        $groupByHour = true;
        
        if ($start_hour === null && $end_hour === null && !$isOneDayContext) {
            $groupByHour = false;
        }

        // Construction du Select
        $sql = "SELECT DATE(m.create_date) as pack_date, t.meter_type, COUNT(m.id) as total_meters";
        if ($groupByHour) {
            $sql .= ", HOUR(m.create_date) as pack_hour ";
        }
        $sql .= " FROM meter m JOIN meter_type t ON m.id_meter_type = t.id WHERE 1=1 ";
        
        $execParams = [];

        if ($id_meter_type) {
            $sql .= " AND m.id_meter_type = :id_type ";
            $execParams[':id_type'] = $id_meter_type;
        }
        // --- CORRECTION DU FILTRE PAR DATE ET HEURE ---
        if ($start_date) {
            // Si l'heure n'est pas précisée, on commence à 00:00:00
            $sh = ($start_hour !== null) ? sprintf('%02d', $start_hour) : '00';
            $sql .= " AND m.create_date >= :start_datetime ";
            $execParams[':start_datetime'] = "$start_date $sh:00:00";
        }
        
        if ($end_date) {
            // Si l'heure de fin n'est pas précisée, on termine à 23:59:59
            $eh = ($end_hour !== null) ? sprintf('%02d', $end_hour) : '23';
            $sql .= " AND m.create_date <= :end_datetime ";
            $execParams[':end_datetime'] = "$end_date $eh:59:59";
        }
        
        // OPTIMIZED HOUR FILTERING (Using TIME formatting)
        // Note: Filtering just by hour across multiple days is naturally slow. 
        // If it's for a specific shift, it's usually combined with a date.
        // if ($start_hour !== null) {
        //     $sql .= " AND TIME(m.create_date) >= :start_hour ";
        //     $execParams[':start_hour'] = str_pad($start_hour, 2, '0', STR_PAD_LEFT) . ":00:00";
        // }
        // if ($end_hour !== null) {
        //     $sql .= " AND TIME(m.create_date) <= :end_hour ";
        //     $execParams[':end_hour'] = str_pad($end_hour, 2, '0', STR_PAD_LEFT) . ":59:59";
        // }

        // Construction du Group By
        if ($groupByHour) {
            $sql .= " GROUP BY pack_date, pack_hour, t.meter_type ORDER BY pack_date ASC, pack_hour ASC";
        } else {
            $sql .= " GROUP BY pack_date, t.meter_type ORDER BY pack_date ASC";
        }

        $stmt = $conn->prepare($sql);
        $stmt->execute($execParams);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(["state" => "s", "data" => $data]);
    }
}
?>