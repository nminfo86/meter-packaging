<?php

/*
 * To change this license header, choose License Headers in Project Properties.
 * To change this template file, choose Tools | Templates
 * and open the template in the editor.
 */

/**
 * Description of Config
 *
 * @author Nminfo
 */

date_default_timezone_set('Africa/Algiers');

class Config {


    public static $box_status_open = "open";
    public static $box_status_closed = "closed";
    
    public static $box_full = "box-full";
   

//************** ******************** MESSAGES ******************************************//
// Messages to display to users
// The messages in global.js file must be the same as these
// Please see js/global.js file

    public static $user_error = "Ooops! there was a problem. ";
// this message must be the same as the variable noDataFound in Global.js
    public static $no_data_found = "no-data-found";
    public static $data_exist = "data-exist";

    public static $user_not_found = "user-not-found";
    public static $user_still_blocked = "user-still-blocked";

//********************************** BARCODE VALIDATION **********************************//
// Used by DbServices::validateBarcodeFormat() to reject malformed meter barcodes
// BEFORE a box/palette is created from them (see production incident on SGT34-K meters).

    // Longueur exacte attendue pour un code-barres compteur (12 chiffres)
    public static $barcode_length = 12;

    // Liste blanche des codes fabricant valides (2 premiers chiffres du code-barres)
    // 85 = HEXING
    public static $valid_manufacturer_codes = ['85'];

    // Année de production minimale acceptée (2 chiffres, ex: 24 = 2024).
    // La borne haute est calculée dynamiquement (année courante + 1) afin de tolérer
    // la production anticipée des compteurs de l'année suivante, sans retouche annuelle.
    public static $production_year_min = 24;

//********************************** CONFIG VARIABLES ************************************//

    // URL de base du serveur MES, accessible depuis le serveur PHP.
    // Utiliser http://localhost:8090 si le MES est sur la même machine.
    public static $mes_api_base_url = "http://192.168.1.200:8090";

    // The path of the log file ,
    // this variable is used in functions.php/addTrace()
    public static $log_file_path= "/logs/my-logs.log";

}

