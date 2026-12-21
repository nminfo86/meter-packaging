<?php
require_once "Config.php";

class BarcodeFormat {
    static function validate($barcode, $typeName, $modelCode, $checkProductionYear = true) {
        if (strlen($barcode) !== Config::$barcode_length) {
            return [
                "valid" => false,
                "message" => "Code-barres invalide : longueur attendue " . Config::$barcode_length . " chiffres (reçu : " . strlen($barcode) . ")."
            ];
        }

        if (!preg_match('/^\d+$/', $barcode)) {
            return ["valid" => false, "message" => "Code-barres invalide : seuls des chiffres sont autorisés."];
        }

        $manufacturerCode = substr($barcode, 0, 2);
        if (!in_array($manufacturerCode, Config::$valid_manufacturer_codes, true)) {
            return ["valid" => false, "message" => "Code-barres invalide : fabricant inconnu (code $manufacturerCode)."];
        }

        if ($checkProductionYear) {
            $yearCode = substr($barcode, 2, 2);
            $currentYear = intval(date('y'));
            $minYear = Config::$production_year_min;
            $maxYear = $currentYear + 1;
            $yearInt = intval($yearCode);
            if ($yearInt < $minYear || $yearInt > $maxYear) {
                return ["valid" => false, "message" => "Code-barres invalide : année de production incorrecte ($yearCode)."];
            }
        }

        $modelCodeStr = strval($modelCode);
        $codeLength = strlen($modelCodeStr);
        $scannedModelCode = substr($barcode, 4, $codeLength);
        if ($scannedModelCode !== $modelCodeStr) {
            return [
                "valid" => false,
                "message" => "Code-barres invalide : ce compteur n'est pas un $typeName (code trouvé : $scannedModelCode, attendu : $modelCodeStr)."
            ];
        }

        return ["valid" => true];
    }
}
