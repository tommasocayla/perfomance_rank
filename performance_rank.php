<?php
session_start();

ob_start();

if (!class_exists("ShiftConstants")) {
    class ShiftConstants
    {
        public const MORNING = "Mattina";
        public const EVENING = "Sera";
        public const DEFAULT_THRESHOLD_HOUR = 12;
        public const VALID_SHIFTS = [self::MORNING, self::EVENING];

        public static function isValidShift(string $shift): bool
        {
            return in_array($shift, self::VALID_SHIFTS, true);
        }
    }
}

if (!function_exists("determine_shift")) {
    /**
     * Determina il turno (Mattina/Sera) basato sull'orario di inizio
     * @param string|null $start_time 'H:i:s' o qualsiasi stringa parseable da strtotime, o timestamp numerico
     * @param int $threshold_hour Ora di soglia per separare mattina/sera (default: 12)
     * @return string 'Mattina' | 'Sera'
     */
    function determine_shift(
        ?string $start_time,
        int $threshold_hour = 12
    ): string {
        if (empty($start_time)) {
            return ShiftConstants::MORNING;
        }
        $timestamp = is_numeric($start_time)
            ? (int) $start_time
            : strtotime($start_time);
        if ($timestamp === false || $timestamp === 0) {
            return ShiftConstants::MORNING;
        }
        $hour = (int) date("H", $timestamp);
        return $hour >= $threshold_hour
            ? ShiftConstants::EVENING
            : ShiftConstants::MORNING;
    }
}

if (!function_exists("add_shift_to_dataset")) {
    /**
     * Aggiunge il campo 'turno' a un array di righe con campo start_time (in place)
     */
    function add_shift_to_dataset(
        array &$data,
        string $start_time_field = "start_time",
        int $threshold_hour = 12
    ): void {
        foreach ($data as &$row) {
            $start_time = $row[$start_time_field] ?? null;
            $row["turno"] = determine_shift($start_time, $threshold_hour);
        }
        unset($row);
    }
}

if (!function_exists("get_shift_statistics")) {
    
    function get_shift_statistics(array $data): array
    {
        $stats = [
            "total" => count($data),
            "mattina" => 0,
            "sera" => 0,
            "invalid" => 0,
        ];
        foreach ($data as $row) {
            $shift = $row["turno"] ?? "invalid";
            if ($shift === ShiftConstants::MORNING) {
                $stats["mattina"]++;
            } elseif ($shift === ShiftConstants::EVENING) {
                $stats["sera"]++;
            } else {
                $stats["invalid"]++;
            }
        }
        if ($stats["total"] > 0) {
            $stats["mattina_percent"] = round(
                ($stats["mattina"] / $stats["total"]) * 100,
                1
            );
            $stats["sera_percent"] = round(
                ($stats["sera"] / $stats["total"]) * 100,
                1
            );
        } else {
            $stats["mattina_percent"] = 0;
            $stats["sera_percent"] = 0;
        }
        return $stats;
    }
}

if (!function_exists("validate_shift_time")) {
    /**
     * Valida una coppia start/end e restituisce anche il turno calcolato
     * @return array{isValid:bool,errors:array,shift:string}
     */
    function validate_shift_time(
        ?string $start_time,
        ?string $end_time = null
    ): array {
        $result = [
            "isValid" => true,
            "errors" => [],
            "shift" => ShiftConstants::MORNING,
        ];

        if (empty($start_time)) {
            $result["isValid"] = false;
            $result["errors"][] = "Orario di inizio mancante";
            return $result;
        }

        $start_ts = strtotime($start_time);
        if ($start_ts === false) {
            $result["isValid"] = false;
            $result["errors"][] = "Formato orario di inizio non valido";
            return $result;
        }

        $result["shift"] = determine_shift(
            $start_time,
            ShiftConstants::DEFAULT_THRESHOLD_HOUR
        );

        if (!empty($end_time)) {
            $end_ts = strtotime($end_time);
            if ($end_ts === false) {
                $result["isValid"] = false;
                $result["errors"][] = "Formato orario di fine non valido";
            } elseif ($end_ts <= $start_ts) {
                $result["isValid"] = false;
                $result["errors"][] =
                    "Orario di fine deve essere successivo a quello di inizio";
            }
        }
        return $result;
    }
}

$isAutista =
    isset($_SESSION["user_ruolo"]) && $_SESSION["user_ruolo"] === "Autista";
$myIdanag = isset($_SESSION["user_idanag"])
    ? (int) $_SESSION["user_idanag"]
    : 0;

ini_set("display_errors", 1);
error_reporting(E_ALL);

/**
 * Redirect compatibile iOS A2HS verso $target (niente 302 server-side)
 */
function app_redirect(string $target): void
{
    ?>
  <!DOCTYPE html>
  <html lang="it">
  <head>
    <meta charset="UTF-8">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Performance Uber">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#f4f7f6">
    <link rel="apple-touch-icon" href="icon.png">
    <link rel="icon" type="image/png" href="icon.png">
    <link rel="apple-touch-startup-image" href="splash.png" media="(orientation: portrait)">
    <title>Reindirizzamento…</title>
  </head>
  <body style="background:#f4f7f6;margin:0">
    <script>
      (function(){
        var t = <?= json_encode($target) ?>;
        if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone) {
          window.location.replace(t);
        } else {
          window.location.href = t;
        }
      })();
    </script>
    <noscript>Vai a <a href="<?= htmlspecialchars(
        $target,
        ENT_QUOTES
    ) ?>"><?= htmlspecialchars($target, ENT_QUOTES) ?></a></noscript>
  </body>
  </html>
  <?php exit();
}

// START: Inline auth router (login/logout) + DB connection (PHP 7.4)
require_once "../functions/fnct_connessione.php";

$errore_login = ''; // raccolta messaggi errore login inline

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Compat: se non arriva 'action' ma ci sono username/password → tratta come login
    $action = isset($_POST['action']) ? (string)$_POST['action'] : (isset($_POST['username'], $_POST['password']) ? 'login' : '');

    if ($action === 'login') {
        $username = isset($_POST['username']) ? trim((string)$_POST['username']) : '';
        $password = isset($_POST['password']) ? (string)$_POST['password'] : '';

        if ($username !== '' && $password !== '') {
            $password_md5 = md5($password);

            if ($stmt = mysqli_prepare($connessione, "SELECT IDANAG, TIPO, password, cognome, nome FROM anagrafica WHERE username = ? AND password = ? LIMIT 1")) {
                mysqli_stmt_bind_param($stmt, "ss", $username, $password_md5);
                mysqli_stmt_execute($stmt);
                $res = mysqli_stmt_get_result($stmt);

                if ($res && mysqli_num_rows($res) === 1) {
                    $user = mysqli_fetch_assoc($res);
                    $idanag = (int)$user['IDANAG'];

                    // Stessa lista admin del login.php
                    $admin_ids = [58, 89, 107332, 101083, 940];
                    $ruolo = in_array($idanag, $admin_ids, true) ? 'Amministratore' : 'Autista';

                    // Set session per la dashboard (coerente col codice esistente)
                    $_SESSION['user_idanag'] = $user['IDANAG'];
                    $_SESSION['user_nome_completo']  = trim($user['nome'] . ' ' . $user['cognome']);
                    $_SESSION['user_nome_completo2'] = trim($user['nome'] . ' ' . substr((string)$user['cognome'], 2));
                    $_SESSION['user_ruolo'] = $ruolo;

                    // Reload morbido della stessa pagina (no salto di pagina)
                    app_redirect(basename($_SERVER['PHP_SELF']));
                } else {
                    $errore_login = 'Username o password non corretti.';
                }
            } else {
                $errore_login = 'Errore nella preparazione della query.';
            }
        } else {
            $errore_login = 'Per favore, inserisci sia username che password.';
        }
    } elseif ($action === 'logout') {
        // Logout inline: pulizia sessione e ritorno alla stessa pagina in stato guest
        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params["path"], $params["domain"],
                $params["secure"], $params["httponly"]
            );
        }
        session_destroy();
        // riapre una nuova sessione vuota per coerenza con il resto della pagina
        session_start();
        app_redirect(basename($_SERVER['PHP_SELF']));
    }
}
// END: Inline auth router (login/logout) + DB connection


// === DEFINIZIONE TESTI ===
$t = [
    "page_title" => "Performance Uber - Analisi Rendimento",
    "main_header" => "Analisi Rendimento e Performance Autisti",
    "label_from_date" => "Dal Giorno:",
    "label_to_date" => "Al Giorno:",
    "label_earnings" => "Incassi",
    "option_with_bonus" => "Con bonus",
    "option_without_bonus" => "Senza bonus",
    "label_driver_type" => "Tipo Autista",
    "option_all" => "Tutti",
    "option_uber_only" => "Solo Uber",
    "label_shift_type" => "Tipo Turno",
    "option_all_shifts" => "Tutti i turni",
    "option_morning_only" => "Solo Mattina",
    "option_evening_only" => "Solo Sera",
    "label_apply_bonus" => "Bonus Posizione",
    "label_overtime_bonus" => "Bonus Ore Turno",
    "option_yes" => "Sì",
    "option_no" => "No",
    "button_update" => "Aggiorna Classifica",
    "card_header_final_ranking" => "Classifica Finale dal %s al %s",
    "history_title" =>
        '🏆 Albo d\'Oro - Winner Winner Chicken Dinner (Ultimi 7 Giorni)',
    "th_rank" => "Pos.",
    "th_driver_name" => "Nome Autista",
    "th_area_performance" => "Area Performance",
    "th_avg_points" => "Media Punti / Giorno",
    "th_hourly_rate" => "€ / Ora",
    "th_total_points" => "Punti Totali",
    "th_days_tracked" => "Giorni Rilevati",
    "th_shift_distribution" => "Distribuzione Turni",
    "th_bonus_first" => "P. 1° Posto / G",
    "th_bonus_last" => "P. Ultimo / G",
    "th_overtime_pts" => "P. Straordinari / G",
    "th_undertime_pts" => "P. Ore Mancanti / G",
    "th_notes" => "Note",
    "modal_title" => "Dettaglio Performance",
    "modal_daily_summary_for" => "Andamento giornaliero per:",
    "modal_th_day" => "Giorno",
    "modal_th_earnings" => "Incasso",
    "modal_th_hourly_rate" => "€/Ora",
    "modal_th_day_avg" => "Media Turno",
    "modal_th_position" => "Pos. Turno",
    "modal_th_points_earned" => "Punti Ottenuti",
    "explanation_title" => "Come Funziona la Classifica? 👨‍🏫",
    "exp_p1_title" => "1. Due Competizioni Separate: Mattina ☀️ e Sera 🌙",
    "exp_p1_text" =>
        "Per garantire equità, ogni giorno vengono create **due classifiche separate**: una per gli autisti del turno di mattina e una per quelli del turno di sera. Questo perché sappiamo che il potenziale di incasso è diverso. Ogni autista viene quindi confrontato solo con i colleghi che hanno lavorato nelle sue stesse condizioni.",
    "exp_p2_title" => "2. I Punti Performance (relativi al turno) 👍👎",
    "exp_p2_text" =>
        "Calcoliamo l'incasso **medio** per ogni turno (mattina e sera). Se un autista incassa di più della media *del suo turno*, ottiene punti positivi. Se incassa di meno, ottiene punti negativi. Questo misura l'efficienza in modo equo e normalizzato.",
    "exp_p3_title" => "3. Il Bonus Competizione (per turno) 🏅",
    "exp_p3_text" =>
        "[Questo parametro può essere ATTIVO (se il bottone sotto è di colore verde) o SPENTO (se il bottone sotto è di colore grigio)] - Nei turni (mattina o sera) con almeno 3 autisti, il primo classificato del gruppo riceve un premio e l'ultimo una penalità. Questo bonus premia chi eccelle all'interno del proprio turno.",
    "bonus_status_active" => "Bonus Posizione",
    "bonus_status_inactive" => "Bonus Posizione",
    "overtime_status_active" => "Bonus Ore Turno",
    "overtime_status_inactive" => "Bonus Ore Turno",
    "exp_p4_title" => "4. Il Bonus/Malus Dedizione (9 Ore) 💪",
    "exp_p4_text" =>
        "[Questo parametro può essere ATTIVO (se il bottone sotto è di colore verde) o SPENTO (se il bottone sotto è di colore grigio)] - Il turno di lavoro standard è di **9 ore per tutti**. Chi con costanza supera le 9 ore riceve un bonus sulla media punti finale. Chi invece lavora costantemente meno delle 9 ore previste riceve una piccola penalità. Questo meccanismo premia l'impegno e la disciplina.",
    "exp_p5_title" => "5. La Classifica Finale ⚖️",
    "exp_p5_text" =>
        "La classifica generale è ordinata per la MEDIA PUNTI, che unisce l'efficienza normalizzata per turno (Punti Performance + Bonus di Turno) con il premio/malus per la dedizione (Ore di Lavoro). Questo dà una visione completa della qualità e dell'impegno dell'autista.",
    "tier_elite" => "Fuoriclasse",
    "tier_solid" => "Performance Solida",
    "tier_average" => "In Media",
    "tier_warning" => "Da Monitorare",
    "tier_critical" => "Area Critica",
    "tier_urgent" => "Intervento Urgente",
    "no_data_message" =>
        "Nessun dato trovato per il periodo selezionato. Prova a modificare i filtri.",
    // TOOLTIPS
    "tooltip_rank" => "Posizione in classifica generale.",
    "tooltip_area_performance" =>
        "Fascia di performance basata sulla media punti.",
    "tooltip_avg_points" =>
        "La media di tutti i punti giornalieri accumulati. È la metrica principale per la classifica.",
    "tooltip_hourly_rate" =>
        "La media dell'incasso orario registrato ogni giorno. Misura l'efficienza assoluta.",
    "tooltip_shift_distribution" =>
        "Percentuale di turni diurni (sole) e notturni (luna) svolti nel periodo.",
    "tooltip_position_points" =>
        "Bonus/Malus per 1° e ultimo posto nel proprio turno.",
    "tooltip_shift_hours_points" =>
        "Bonus/Malus per le ore lavorate in più o in meno rispetto alle 9 standard.",
    "tooltip_total_points" =>
        "La somma totale di tutti i punti (performance e bonus) nel periodo.",
    "tooltip_days_tracked" =>
        "Numero di giorni in cui l'autista ha lavorato nel periodo selezionato.",
];
// ——— Capitolo: Goals settimanali ———
$t["goals_expl_title"] = "📅 Come funzionano i Goals settimanali Uber";
$t["goals_p1_title"] = "1. Da dove partiamo (Baseline)";
$t["goals_p1_text"] =
    "Ogni lunedì calcoliamo la tua <strong>media punti</strong> sugli <strong>ultimi 7 turni Uber</strong> (solo righe “GIORNALIERA”). Questo valore è la tua baseline.";
$t["goals_p2_title"] = "2. Target settimanale (Obiettivo)";
$t["goals_p2_text"] =
    "Il target è un <strong>piccolo passo avanti</strong> rispetto alla baseline: circa <strong>+10%</strong> se stai già andando bene, fino a <strong>+20–30%</strong> se sei in difficoltà. L’obiettivo è migliorare un po’ alla volta, non essere perfetti subito.";
$t["goals_p3_title"] = "3. Barra di progresso";
$t["goals_p3_text"] =
    "Nella dashboard vedi una barra che può andare in <strong>negativo</strong> (sotto la baseline) o superare il <strong>100%</strong> (se oltrepassi il target). Accanto trovi anche l’<strong>incasso medio €/h</strong> (solo per orientarti: può variare con la stagione).";
$t["goals_p4_title"] = "4. Promemoria e accesso";
$t["goals_p4_text"] =
    "Il <strong>giovedì</strong> ricevi un WhatsApp con l’aggiornamento degli ultimi 7 turni. Per accedere usa <strong>le stesse credenziali</strong> dell’app <em>Truescany</em>.";
$t["goals_p5_title"] = "5. Esempio super‑semplice";
$t["goals_p5_text"] =
    "Se la tua baseline è <strong>−6,50 pt</strong>, il sistema può assegnare un target di <strong>−5,20 pt</strong>. Significa: prova a fare un po’ meglio. Se sei già molto sopra lo zero, il passo richiesto sarà più piccolo.";

// ——— Capitolo: Manuale PDF ———
$t["manual_block_title"] = "📘 Manuale operativo dell’autista Uber – Truescany";
$t["manual_block_text"] =
    "Per offrire sempre un servizio di alto livello, usa il nostro <strong>manuale operativo</strong> con procedure, esempi e buone pratiche.";
$t["manual_block_btn"] = "Apri il Manuale PDF";

function getDriverTierInfo($score, $translations)
{
    if ($score > 5) {
        return [
            "name" => $translations["tier_elite"] ?? "Fuoriclasse",
            "class" => "tier-elite",
            "icon" => "🚀",
        ];
    }
    if ($score > 0) {
        return [
            "name" => $translations["tier_solid"] ?? "Performance Solida",
            "class" => "tier-solid",
            "icon" => "👍",
        ];
    }
    if ($score == 0) {
        return [
            "name" => $translations["tier_average"] ?? "In Media",
            "class" => "tier-average",
            "icon" => "⚫",
        ];
    }
    if ($score > -5) {
        return [
            "name" => $translations["tier_warning"] ?? "Da Monitorare",
            "class" => "tier-warning",
            "icon" => "⚠️",
        ];
    }
    if ($score > -10) {
        return [
            "name" => $translations["tier_critical"] ?? "Area Critica",
            "class" => "tier-critical",
            "icon" => "🆘",
        ];
    }
    return [
        "name" => $translations["tier_urgent"] ?? "Intervento Urgente",
        "class" => "tier-urgent",
        "icon" => "🚨",
    ];
}

$autista_cognome = "";
$autisti_id_map = [];
$autisti_nome_map = [];

// START: Safe fetch cognome per Autista (evita Notice se non loggato)
if (isset($_SESSION["user_ruolo"]) && $_SESSION["user_ruolo"] === "Autista" && isset($_SESSION["user_idanag"])) {
    $stmt_autista = mysqli_prepare(
        $connessione,
        "SELECT cognome FROM anagrafica WHERE IDANAG = ?"
    );
    if ($stmt_autista) {
        mysqli_stmt_bind_param($stmt_autista, "i", $_SESSION["user_idanag"]);
        mysqli_stmt_execute($stmt_autista);
        $result_autista = mysqli_stmt_get_result($stmt_autista);
        if ($row_autista = mysqli_fetch_assoc($result_autista)) {
            $cognome_parts = explode("-", (string)$row_autista["cognome"]);
            $autista_cognome = strtoupper(trim((string)end($cognome_parts)));
        }
        mysqli_stmt_close($stmt_autista);
    }
}
// END: Safe fetch cognome per Autista

// START: Safe user_session_data (evita Notice da guest)
$user_session_data = json_encode([
    "id"   => isset($_SESSION["user_idanag"]) ? (int)$_SESSION["user_idanag"] : 0,
    "role" => isset($_SESSION["user_ruolo"])  ? (string)$_SESSION["user_ruolo"] : "?",
], JSON_UNESCAPED_UNICODE);
// END: Safe user_session_data


// === STEP 0.5: TROVA IL VINCITORE DI IERI ===
$winner_yesterday = null;
if ((int) date("Hi") >= 1111) {
    // <-- mostrare da 11:11 in poi
    $ieri_per_winner = date("Y-m-d", strtotime("yesterday"));

    $query_winner = "
        SELECT
            us.nome,
            us.importo,
            na.NOME AS nome_vincitore
        FROM uber_stats AS us
        LEFT JOIN newai_autisti AS na
          ON LOWER(SUBSTRING_INDEX(us.nome, ' ', 1)) = LOWER(SUBSTRING_INDEX(na.nome, ' ', -1))
        WHERE
            us.giorno = ?
            AND us.nome <> ''
            AND us.nome NOT LIKE '%MENSILE%'
            AND us.nome <> ' MEDIA GIORNALIERA'
        ORDER BY us.importo DESC
        LIMIT 1
    ";

    $stmt_winner = mysqli_prepare($connessione, $query_winner);
    mysqli_stmt_bind_param($stmt_winner, "s", $ieri_per_winner);
    mysqli_stmt_execute($stmt_winner);
    $result_winner = mysqli_stmt_get_result($stmt_winner);
    if ($row_winner = mysqli_fetch_assoc($result_winner)) {
        $winner_yesterday = [
            "nome" => trim(
                $row_winner["nome_vincitore"] ?? $row_winner["nome"]
            ),
            "importo" => floatval(
                str_replace([",", "€"], [".", ""], trim($row_winner["importo"]))
            ),
        ];
    }
    mysqli_stmt_close($stmt_winner);
}

// === STEP 0.6: CALCOLO STORICO CHICKEN DINNER (ULTIMI 7 GIORNI) ===
$winners_history = [];

// 👉 NUOVA QUERY: usa SEMPRE uber_stats e segue la logica richiesta (ORDER BY importo DESC LIMIT 1)
$query_history = "
    SELECT
        us.nome,
        us.importo,
        na.NOME AS nome_vincitore
    FROM uber_stats AS us
    LEFT JOIN newai_autisti AS na
      ON LOWER(SUBSTRING_INDEX(us.nome, ' ', 1)) = LOWER(SUBSTRING_INDEX(na.nome, ' ', -1))
    WHERE
        us.giorno = ?
        AND us.nome <> ''
        AND us.nome NOT LIKE '%MENSILE%'
        AND us.nome <> ' MEDIA GIORNALIERA'
    ORDER BY us.importo DESC
    LIMIT 1
";

for ($i = 2; $i <= 7; $i++) {
    // Parte da 2 (l'altro ieri) fino a 7 giorni fa
    $day_to_check = date("Y-m-d", strtotime("-$i days"));
    $stmt_history = mysqli_prepare($connessione, $query_history);

    // 👉 Prima era "ss" (due parametri). Ora è un SOLO parametro data.
    mysqli_stmt_bind_param($stmt_history, "s", $day_to_check);

    mysqli_stmt_execute($stmt_history);
    $result_history = mysqli_stmt_get_result($stmt_history);
    if ($row_history = mysqli_fetch_assoc($result_history)) {
        $winners_history[] = [
            "giorno" => $day_to_check,
            "nome" => trim(
                $row_history["nome_vincitore"] ?? $row_history["nome"]
            ),
            // Mantengo la tua pipeline di normalizzazione numerica già presente nel file:
            "valore" => floatval(
                str_replace(
                    [",", "€"],
                    [".", ""],
                    trim($row_history["importo"])
                )
            ),
        ];
    }
    mysqli_stmt_close($stmt_history);
}

// === STEP 1: GESTIONE FILTRI ===
$default_start_date = date("Y-m-d", strtotime("-30 days"));
$default_end_date = date("Y-m-d", strtotime("yesterday"));
$start_date = $default_start_date;
$end_date = $default_end_date;
if (isset($_GET["periodo"])) {
    switch ($_GET["periodo"]) {
        case "ultimo_mese":
            $start_date = date("Y-m-d", strtotime("-30 days"));
            break;
        case "ultimi_3_mesi":
            $start_date = date("Y-m-d", strtotime("-90 days"));
            break;
        case "ultimi_6_mesi":
            $start_date = date("Y-m-d", strtotime("-180 days"));
            break;
        case "da_inizio_anno":
            $start_date = date("Y-01-01");
            break;
    }
} elseif (isset($_GET["start_date"]) && !empty($_GET["start_date"])) {
    $start_date = $_GET["start_date"];
    $end_date =
        isset($_GET["end_date"]) && !empty($_GET["end_date"])
            ? $_GET["end_date"]
            : $default_end_date;
}
$include_bonus = isset($_GET["include_bonus"]) ? $_GET["include_bonus"] : "yes";
$tipo_autista = isset($_GET["tipo_autista"]) ? $_GET["tipo_autista"] : "tutti";
$apply_bonus = isset($_GET["apply_bonus"]) ? $_GET["apply_bonus"] : "yes";
$apply_overtime = isset($_GET["apply_overtime"])
    ? $_GET["apply_overtime"]
    : "yes";
$filter_turno = isset($_GET["filter_turno"]) ? $_GET["filter_turno"] : "tutti";
if (isset($_SESSION["user_ruolo"]) && $_SESSION["user_ruolo"] === "Autista") {
    $apply_bonus   = "no";
    $apply_overtime = "no";
    $filter_turno   = "tutti";
}
$ieri = date("Y-m-d", strtotime("yesterday"));
$end_effettiva = $end_date < $ieri ? $end_date : $ieri;
$table_name = $include_bonus == "yes" ? "uber_stats" : "uber_stats_sine";

// === STEP 2: RACCOLTA DATI GREZZI DAL DATABASE (CON NOME) ===
$query = "
    SELECT
        us.giorno, us.nome, us.importo, na.IDANAG, na.NOME as nome_anagrafica,
        sub_macro.start_time, sub_macro.end_time
    FROM {$table_name} us
    LEFT JOIN newai_autisti na ON LOWER(SUBSTRING_INDEX(us.nome, ' ', 1)) = LOWER(SUBSTRING_INDEX(na.nome, ' ', -1))
    LEFT JOIN (
        SELECT datamac, IDANAG, MIN(orauscrim) AS start_time, MAX(oraenrim) AS end_time
        FROM macro WHERE deleted = 0 AND idserv = 25 GROUP BY datamac, IDANAG
    ) AS sub_macro ON us.giorno = sub_macro.datamac AND na.IDANAG = sub_macro.IDANAG
    WHERE us.ferie = 0 AND us.importo > 0 AND us.giorno BETWEEN ? AND ? AND (UPPER(us.nome) LIKE '%GIORNALIERA%')
AND (UPPER(us.nome) NOT LIKE '%MENSILE%')";
if ($tipo_autista == "solo_uber") {
    $query .= " AND na.solouber = 1";
}
$stmt = mysqli_prepare($connessione, $query);
mysqli_stmt_bind_param($stmt, "ss", $start_date, $end_effettiva);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$rawData = [];
while ($row = mysqli_fetch_assoc($result)) {
    $nome = trim($row["nome"]);
    if (
        $nome === "" ||
        preg_match('/^\s*MEDIA\s+GIORNALIERA\s*$/i', $nome) || // esclude riga di media
        stripos($nome, "MENSILE") !== false || // esclude qualsiasi "MENSILE"
        stripos($nome, "GIORNALIERA") === false // accetta SOLO se contiene "GIORNALIERA"
    ) {
        continue;
    }
    if (!isset($autisti_id_map[$nome]) && $row["IDANAG"]) {
        $autisti_id_map[$nome] = $row["IDANAG"];
    }
    if (!isset($autisti_nome_map[$nome]) && $row["nome_anagrafica"]) {
        $autisti_nome_map[$nome] = trim($row["nome_anagrafica"]);
    }
    $row["importo"] = floatval(
        str_replace([",", "€"], [".", ""], trim($row["importo"]))
    );

    // UTILIZZO DELLA FUNZIONE CENTRALIZZATA
    $row["turno"] = determine_shift($row["start_time"]);

    $rawData[] = $row;
}

// === STEP 2.1: FILTRAGGIO DATI PER TURNO (SE SELEZIONATO) ===
if ($filter_turno !== "tutti") {
    $targetTurno =
        $filter_turno === "mattina"
            ? ShiftConstants::MORNING
            : ShiftConstants::EVENING;
    $rawData = array_filter(
        $rawData,
        fn($data) => $data["turno"] === $targetTurno
    );
}

// === STEP 3: RAGGRUPPAMENTO DATI PER GIORNO ===
$dailyData = [];
foreach ($rawData as $data) {
    $dailyData[$data["giorno"]][] = $data;
}

// === FUNZIONI DI SUPPORTO PER CALCOLO ROBUSTO ===
function ugw_percentile(array $arr, float $p)
{
    $n = count($arr);
    if ($n === 0) {
        return 0.0;
    }
    sort($arr, SORT_NUMERIC);
    if ($n === 1) {
        return (float) $arr[0];
    }
    $rank = ($n - 1) * $p;
    $low = (int) floor($rank);
    $high = (int) ceil($rank);
    if ($low === $high) {
        return (float) $arr[$low];
    }
    $w = $rank - $low;
    return (float) ($arr[$low] * (1 - $w) + $arr[$high] * $w);
}
function ugw_winsorize(array $values, float $pLow, float $pHigh)
{
    if (empty($values)) {
        return [];
    }
    $lo = ugw_percentile($values, $pLow);
    $hi = ugw_percentile($values, $pHigh);
    $out = [];
    foreach ($values as $v) {
        if ($v < $lo) {
            $out[] = $lo;
        } elseif ($v > $hi) {
            $out[] = $hi;
        } else {
            $out[] = $v;
        }
    }
    return $out;
}
function ugw_weighted_mean(array $values, array $weights)
{
    $num = 0.0;
    $den = 0.0;
    foreach ($values as $i => $v) {
        $w = isset($weights[$i]) ? (float) $weights[$i] : 0.0;
        if ($w <= 0) {
            continue;
        }
        $num += $v * $w;
        $den += $w;
    }
    return $den > 0 ? $num / $den : 0.0;
}
function ugw_hours_between(?string $start, ?string $end)
{
    if (empty($start) || empty($end)) {
        return 0.0;
    }
    $ts = strtotime($start);
    $te = strtotime($end);
    if (!$ts || !$te || $te <= $ts) {
        return 0.0;
    }
    return ($te - $ts) / 3600.0;
}
function ugw_clamp($x, $min, $max)
{
    return max($min, min($max, $x));
}

/**
 * Calcola il riferimento "giusto" per un turno (Mattina/Sera):
 * - esclude dal riferimento le micro-sessioni (< 2h)
 * - winsorizza gli incassi a P10–P90
 * - media pesata con peso = min(1, ore/9)
 */
function ugw_turno_reference(
    array $groupRows,
    float $winsorLow = 0.1,
    float $winsorHigh = 0.9,
    float $minHoursRef = 2.0,
    float $stdHours = 9.0
) {
    // prepara vettori per riferimento
    $vals_for_ref = [];
    $w_for_ref = [];
    foreach ($groupRows as $row) {
        $hours = ugw_hours_between(
            $row["start_time"] ?? null,
            $row["end_time"] ?? null
        );
        $weight = $stdHours > 0 ? min(1.0, max(0.0, $hours / $stdHours)) : 0.0;
        // sotto 2h: NON entra nella media di riferimento
        if ($hours >= $minHoursRef) {
            $vals_for_ref[] = (float) $row["importo"];
            $w_for_ref[] = $weight;
        }
    }
    // fallback: se nessuno ha >= 2h, usa tutti (ma pesati)
    if (empty($vals_for_ref)) {
        foreach ($groupRows as $row) {
            $hours = ugw_hours_between(
                $row["start_time"] ?? null,
                $row["end_time"] ?? null
            );
            $weight =
                $stdHours > 0 ? min(1.0, max(0.0, $hours / $stdHours)) : 0.0;
            $vals_for_ref[] = (float) $row["importo"];
            $w_for_ref[] = $weight;
        }
    }
    if (empty($vals_for_ref)) {
        return 0.0;
    }

    // winsor su tutti i valori di riferimento (percentili P10-P90)
    $all_vals = $vals_for_ref; // array "non pesato" per calcolo percentili
    $wins = ugw_winsorize($all_vals, $winsorLow, $winsorHigh);

    // media pesata (pesatura per ore già calcolata in $w_for_ref)
    return ugw_weighted_mean($wins, $w_for_ref);
}

// === STEP 4: CALCOLO PUNTI E ORE (ROBUSTO CON PESI & CAP) ===
$processedDailyResults = [];
$standard_shift_seconds = 9 * 3600;
$std_hours = 9.0; // ore standard per il peso
$winsor_low = 0.1; // P10
$winsor_high = 0.9; // P90
$min_hours_ref = 2.0; // sotto 2h non partecipi al riferimento del turno
$cap_points = 30.0; // cap giornaliero ±30
$overtime_multiplier = 0.5;
$undertime_multiplier = 0.25;

foreach ($dailyData as $giorno => $autistiDelGiorno) {
    if (count($autistiDelGiorno) < 1) {
        continue;
    }

    // Split per turno usando le costanti
    $autistiMattina = array_filter(
        $autistiDelGiorno,
        fn($a) => $a["turno"] === ShiftConstants::MORNING
    );
    $autistiSera = array_filter(
        $autistiDelGiorno,
        fn($a) => $a["turno"] === ShiftConstants::EVENING
    );

    // Riferimenti robusti del turno (winsor + pesi ore; micro-sessioni escluse)
    $refMattina = !empty($autistiMattina)
        ? ugw_turno_reference(
            $autistiMattina,
            $winsor_low,
            $winsor_high,
            $min_hours_ref,
            $std_hours
        )
        : 0.0;
    $refSera = !empty($autistiSera)
        ? ugw_turno_reference(
            $autistiSera,
            $winsor_low,
            $winsor_high,
            $min_hours_ref,
            $std_hours
        )
        : 0.0;

    // Ordina gruppi per incasso (serve solo per eventuale bonus posizionale)
    if (!empty($autistiMattina)) {
        usort($autistiMattina, fn($a, $b) => $b["importo"] <=> $a["importo"]);
    }
    if (!empty($autistiSera)) {
        usort($autistiSera, fn($a, $b) => $b["importo"] <=> $a["importo"]);
    }

    $processGroup = function ($group, $group_reference, $apply_bonus_flag) use (
        $standard_shift_seconds,
        $overtime_multiplier,
        $undertime_multiplier,
        $std_hours,
        $cap_points
    ) {
        $results = [];
        $numAutisti = count($group);
        if ($numAutisti === 0) {
            return [];
        }

        // Calcolo "bonus posizione" classico (rimane com'è; per Autista è OFF)
        $valoreBonus = 0;
        if ($apply_bonus_flag == "yes" && $numAutisti >= 3) {
            $incassoMassimo = $group[0]["importo"];
            $incassoMinimo = $group[$numAutisti - 1]["importo"];
            $differenzaIncassi = $incassoMassimo - $incassoMinimo;
            $valoreBonus = $differenzaIncassi * 0.1;
        }

        foreach ($group as $rank => $autista) {
            // ore del turno e peso
            $start = $autista["start_time"] ?? null;
            $end = $autista["end_time"] ?? null;
            $hours = ugw_hours_between($start, $end);
            $peso =
                $std_hours > 0 ? min(1.0, max(0.0, $hours / $std_hours)) : 0.0;

            // punti performance contro riferimento robusto
            $p_perf_raw =
                $group_reference > 0
                    ? ($autista["importo"] / $group_reference - 1.0) * 100.0
                    : 0.0;
            $p_perf_w = $p_perf_raw * $peso; // proporzionale alle ore
            $p_perf = ugw_clamp($p_perf_w, -$cap_points, $cap_points); // cap ±30

            // bonus posizionale (per Autisti è OFF a monte)
            $p_bonus = 0;
            $p_bonus_first = 0;
            $p_bonus_last = 0;
            if ($apply_bonus_flag == "yes" && $numAutisti >= 3) {
                if ($rank === 0) {
                    $p_bonus = $valoreBonus;
                    $p_bonus_first = $valoreBonus;
                } elseif ($rank === $numAutisti - 1) {
                    $p_bonus = -$valoreBonus;
                    $p_bonus_last = -$valoreBonus;
                }
            }

            $punteggioGiornaliero = $p_perf + $p_bonus;

            // straordinario/sotto-orario (solo misurati qui; eventuali punti vengono in STEP 5)
            $overtime_hours = 0;
            $undertime_hours = 0;
            if (!empty($start) && !empty($end)) {
                $ts = strtotime($start);
                $te = strtotime($end);
                if ($te && $ts && $te > $ts) {
                    $duration_seconds = $te - $ts;
                    if ($duration_seconds > $standard_shift_seconds) {
                        $overtime_hours =
                            ($duration_seconds - $standard_shift_seconds) /
                            3600.0;
                    } elseif ($duration_seconds < $standard_shift_seconds) {
                        $undertime_hours =
                            ($standard_shift_seconds - $duration_seconds) /
                            3600.0;
                    }
                }
            }

            $incasso_orario = $autista["importo"]; // resta indicativo come prima

            $results[$autista["nome"]][] = [
                "giorno" => $autista["giorno"],
                "incasso" => $autista["importo"],
                "media_giorno" => $group_reference, // ora è il riferimento "robusto"
                "posizione" => $rank + 1 . " / " . $numAutisti,
                "punti" => $punteggioGiornaliero,
                "overtime_hours" => $overtime_hours,
                "undertime_hours" => $undertime_hours,
                "bonus_first" => $p_bonus_first,
                "bonus_last" => $p_bonus_last,
                "turno" => $autista["turno"],
                "incasso_orario" => $incasso_orario,
                "peso_giorno" => $peso,
            ];
        }
        return $results;
    };

    $risultatiMattina = !empty($autistiMattina)
        ? $processGroup($autistiMattina, $refMattina, $apply_bonus)
        : [];
    $risultatiSera = !empty($autistiSera)
        ? $processGroup($autistiSera, $refSera, $apply_bonus)
        : [];
    $risultatiGiorno = array_merge_recursive($risultatiMattina, $risultatiSera);

    foreach ($risultatiGiorno as $nome => $dati) {
        if (isset($processedDailyResults[$nome])) {
            $processedDailyResults[$nome] = array_merge(
                $processedDailyResults[$nome],
                $dati
            );
        } else {
            $processedDailyResults[$nome] = $dati;
        }
    }
}

// === STEP 5: AGGREGAZIONE FINALE E CLASSIFICA (CON NOME DI BATTESIMO) ===
$finalScores = [];
foreach ($processedDailyResults as $nome => $giorniLavorati) {
    $numGiorniLavorati = count($giorniLavorati);
    if ($numGiorniLavorati == 0) {
        continue;
    }
    $turniMattina = count(
        array_filter(
            $giorniLavorati,
            fn($g) => $g["turno"] === ShiftConstants::MORNING
        )
    );
    $turniSera = $numGiorniLavorati - $turniMattina;
    $percMattina =
        $numGiorniLavorati > 0
            ? round(($turniMattina / $numGiorniLavorati) * 100)
            : 0;
    $percSera = 100 - $percMattina;
    $total_incasso_orario = array_sum(
        array_column($giorniLavorati, "incasso_orario")
    );
    $media_incasso_orario =
        $numGiorniLavorati > 0 ? $total_incasso_orario / $numGiorniLavorati : 0;
    $puntiTotali = array_sum(array_column($giorniLavorati, "punti"));
    $sumPesi = array_sum(array_column($giorniLavorati, "peso_giorno")); // somma dei pesi giorno
    //$mediaPuntiPerformance = ($numGiorniLavorati > 0) ? $puntiTotali / $numGiorniLavorati : 0;
    $mediaPuntiPerformance =
        $sumPesi > 0
            ? $puntiTotali / $sumPesi
            : ($numGiorniLavorati > 0
                ? $puntiTotali / $numGiorniLavorati
                : 0);
    $overtimeBonus = 0;
    $undertimePenalty = 0;
    $avg_bonus_first =
        $numGiorniLavorati > 0
            ? array_sum(array_column($giorniLavorati, "bonus_first")) /
                $numGiorniLavorati
            : 0;
    $avg_bonus_last =
        $numGiorniLavorati > 0
            ? array_sum(array_column($giorniLavorati, "bonus_last")) /
                $numGiorniLavorati
            : 0;
    $avg_overtime_points = 0;
    $avg_undertime_points = 0;
    if ($apply_overtime == "yes") {
        $totalOvertime = array_sum(
            array_column($giorniLavorati, "overtime_hours")
        );
        $avgOvertime =
            $numGiorniLavorati > 0 ? $totalOvertime / $numGiorniLavorati : 0;
        $overtimeBonus = $avgOvertime * $overtime_multiplier;
        $avg_overtime_points = $overtimeBonus;
        $totalUndertime = array_sum(
            array_column($giorniLavorati, "undertime_hours")
        );
        $avgUndertime =
            $numGiorniLavorati > 0 ? $totalUndertime / $numGiorniLavorati : 0;
        $undertimePenalty = $avgUndertime * $undertime_multiplier;
        $avg_undertime_points = -$undertimePenalty;
    }
    $mediaPuntiFinale =
        $mediaPuntiPerformance + $overtimeBonus - $undertimePenalty;

    // Dati dell'autista corrente nel ciclo
    $idanag_corrente = isset($autisti_id_map[$nome])
        ? (int) $autisti_id_map[$nome]
        : 0;
    $nome_visualizzato = $autisti_nome_map[$nome] ?? $nome;

    // SE l'utente è un Autista E l'ID nella classifica non è il suo,
    // allora nascondi il nome.
    if ($isAutista && $idanag_corrente !== $myIdanag) {
        $nome_visualizzato = " "; // Puoi anche usare '*****' se preferisci
    }

    $finalScores[] = [
        "idanag" => $idanag_corrente,
        "nome_report" => $nome,
        "display_name" => $nome_visualizzato, // Usa la nuova variabile
        "punti_totali" => $puntiTotali,
        "giorni_lavorati" => $numGiorniLavorati,
        "media_punti" => $mediaPuntiFinale,
        "media_incasso_orario" => $media_incasso_orario,
        "avg_bonus_first" => $avg_bonus_first,
        "avg_bonus_last" => $avg_bonus_last,
        "avg_overtime_points" => $avg_overtime_points,
        "avg_undertime_points" => $avg_undertime_points,
        "distribuzione_turni" => [
            "mattina" => $percMattina,
            "sera" => $percSera,
        ],
    ];
}
usort($finalScores, fn($a, $b) => $b["media_punti"] <=> $a["media_punti"]);

// START: Mascheratura nomi per utenti con ruolo "Autista" (alias COLLEGA A/B/…)
if ($isAutista) {
    
    if (!function_exists("ugw_alias_label")) {
        function ugw_alias_label(int $i): string
        {
            $i = max(0, $i);
            $label = "";
            do {
                $label = chr(65 + ($i % 26)) . $label;
                $i = intdiv($i, 26) - 1;
            } while ($i >= 0);
            return $label;
        }
    }

    $aliasIndex = 0;
    foreach ($finalScores as $idx => $row) {
        $rowId = isset($row["idanag"]) ? (int) $row["idanag"] : 0;

        // Mantieni il nome reale SOLO per l'utente loggato
        if ($rowId === $myIdanag && $myIdanag > 0) {
            continue;
        }

        // Per tutti gli altri: sostituisci con "COLLEGA <etichetta>"
        $label = ugw_alias_label($aliasIndex++);
        $finalScores[$idx]["display_name"] = "COLLEGA " . $label;
    }
}

// END: Mascheratura nomi per utenti con ruolo "Autista" (alias COLLEGA A/B/…)
?>

<?php
// START: Gate di rendering — se non loggato, mostra login inline ed esci
if (!isset($_SESSION['user_idanag']) || empty($_SESSION['user_idanag'])):
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Login - Performance Uber</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#f4f7f6">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  /* === Uber Move Text (come nel resto della pagina) === */
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextLight.otf") format("opentype");
    font-weight: 300; font-style: normal; font-display: swap;
  }
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextRegular.otf") format("opentype");
    font-weight: 400; font-style: normal; font-display: swap;
  }
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextMedium.otf") format("opentype");
    font-weight: 500; font-style: normal; font-display: swap;
  }
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextBold.otf") format("opentype");
    font-weight: 700; font-style: normal; font-display: swap;
  }

  html, body { height: 100%; }
  body {
    display:flex; align-items:center; justify-content:center;
    min-height: 100dvh; height:auto; overflow:auto; background:#f4f7f6;
    font-family: "Uber Move Text", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, system-ui, sans-serif;
  }
  .login-card { width:100%; max-width:420px; }
</style>

</head>
<body>
  <div class="card shadow-sm login-card">
    <div class="card-body p-4">
      <div class="text-center mb-4">
        <img src="UBER.png" width="150" alt="Logo Uber">
        <h3 class="mt-3">Accesso Area Performance</h3>
      </div>
      <form method="POST" action="">
        <input type="hidden" name="action" value="login">
        <div class="mb-3">
          <label for="username" class="form-label">Username</label>
          <input type="text" class="form-control" id="username" name="username" required autocomplete="username">
        </div>
        <div class="mb-3">
          <label for="password" class="form-label">Password</label>
          <input type="password" class="form-control" id="password" name="password" required autocomplete="current-password">
        </div>
        <?php if (!empty($errore_login)): ?>
          <div class="alert alert-danger" role="alert"><?= htmlspecialchars($errore_login) ?></div>
        <?php endif; ?>
        <div class="d-grid">
          <button type="submit" class="btn btn-primary">Accedi</button>
        </div>
      </form>
    </div>
  </div>
</body>
</html>
<?php
  exit;
endif;
// END: Gate di rendering — login inline
?>


<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <!-- iOS / PWA -->
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Performance Uber">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <!-- Viewport: no pinch-zoom, notch support -->
    <meta name="viewport"
          content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <!-- Colore UI come sfondo pagina -->
    <meta name="theme-color" content="#f4f7f6">

    <title><?= htmlspecialchars($t["page_title"]) ?></title>

    <!-- Icona unica + splash unico (stessa cartella) -->
    <link rel="apple-touch-icon" href="icon.png">
    <link rel="icon" type="image/png" href="icon.png">
    <link rel="apple-touch-startup-image" href="splash.png" media="(orientation: portrait)">

    <!-- Bootstrap & Chart.js -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
	
	
	<!-- START: Chart.js defaults — Uber font -->
<script>
  (function(){
    if (window.Chart && Chart.defaults) {
      Chart.defaults.font.family = '"Uber Move Text", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, system-ui, sans-serif';
      Chart.defaults.font.size = 12;
      Chart.defaults.color = '#111';
      if (Chart.defaults.scales) {
        // griglia soft
        Chart.defaults.scales.linear.grid.color = 'rgba(0,0,0,0.06)';
        Chart.defaults.scales.category.grid.color = 'rgba(0,0,0,0.06)';
      }
      if (Chart.defaults.elements && Chart.defaults.elements.line) {
        Chart.defaults.elements.line.borderWidth = 2;
      }
      if (Chart.defaults.elements && Chart.defaults.elements.point) {
        Chart.defaults.elements.point.radius = 3;
        Chart.defaults.elements.point.hoverRadius = 5;
      }
    }
  })();
</script>
<!-- END: Chart.js defaults — Uber font -->


    <style>
        html { height: 100%; background-color: #f4f7f6; }
/* SOSTITUISCI questa sola regola nel primo <style> */
body {
    font-family: "Roboto", sans-serif;
    font-size: 0.9rem;               /* ↓ riduzione globale */
    padding-top: 1rem;
    padding-bottom: 1rem;
    background-color: #f4f7f6;
}
        
        body.app-standalone {
            padding-top: calc(env(safe-area-inset-top) + 1rem);
            padding-right: env(safe-area-inset-right);
            padding-bottom: calc(env(safe-area-inset-bottom) + 1rem);
            padding-left: env(safe-area-inset-left);
        }

        /* —— Overlay blocco orizzontale (solo mobile) —— */
        .orientation-guard {
            position: fixed; inset: 0;
            display: none; align-items: center; justify-content: center;
            text-align: center; padding: 2rem;
            backdrop-filter: blur(2px);
            z-index: 2147483647;
        }
        .orientation-guard__panel {
            max-width: 28rem;
            border-radius: 1rem;
            padding: 1.25rem 1.5rem;
            background: rgba(0,0,0,.6);
            color: #fff;
            font-size: 1.1rem;
            line-height: 1.35;
        }
        .orientation-guard__emoji { font-size: 2rem; line-height: 1; margin-bottom: .5rem; display: block; }
        @media (orientation: landscape) and (max-width: 1024px) {
            body.lock-landscape .orientation-guard { display: flex; }
        }

        .container { max-width: 1600px; padding-left: 1rem; padding-right: 1rem; }
        .compact-form .form-label { font-size: 0.9rem; margin-bottom: 0.2rem; }
        .compact-form .form-control, .compact-form .form-select, .compact-form .btn-group .btn { font-size: 0.9rem; padding: 0.3rem 0.5rem; }
        .table th, .table td { text-align: center; vertical-align: middle; }
        .table th[data-bs-toggle="tooltip"] { cursor: help; }
        .driver-row-clickable { cursor: pointer; transition: background-color 0.2s; }
        .driver-row-clickable:hover { background-color: #e9ecef; }
        .podium-gold { background-color: #fff7d6; border-left: 5px solid #ffc107; }
        .podium-silver { background-color: #f8f9fa; border-left: 5px solid #adb5bd; }
        .podium-bronze { background-color: #fdf5ef; border-left: 5px solid #cd7f32; }
        .points-positive { color: #198754; font-weight: bold; }
        .points-negative { color: #dc3545; font-weight: bold; }
        .primary-metric { font-size: 1.6rem; font-weight: 500; }
        .explanation { background-color: #ffffff; border-left: 5px solid #0dcaf0; }
        .tier-badge { color: #212529; font-size: 0.85rem; padding: 0.4em 0.7em; border: 1px solid rgba(0,0,0,0.1); }
        .tier-elite { background-color: #d1e7dd; border-color: #a3cfbb !important; }
        .tier-solid { background-color: #e2f0d9; }
        .tier-average { background-color: #e9ecef; }
        .tier-warning { background-color: #fff3cd; border-color: #ffe69c !important; }
        .tier-critical { background-color: #f8d7da; border-color: #f1aeb5 !important; }
        .tier-urgent { background-color: #e2c0c2; color: #6a1a21; border-color: #c49ea2 !important; font-weight: bold;}
        .driver-card { background-color: #fff; border-radius: 0.5rem; padding: 1rem; margin-bottom: 1rem; box-shadow: 0 2px 4px rgba(0,0,0,0.05); border-left: 5px solid #6c757d; }
        .driver-card-clickable { cursor: pointer; transition: background-color 0.2s, transform 0.2s; }
        .driver-card-clickable:hover { background-color: #e9ecef; transform: translateY(-2px); }
        .card-podium-gold { border-left-color: #ffc107; }
        .card-podium-silver { border-left-color: #adb5bd; }
        .card-podium-bronze { border-left-color: #cd7f32; }
        .card-header-info { display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.5rem; }
        .card-rank { font-size: 1.5rem; font-weight: bold; color: #6c757d; }
        .card-driver-name { font-size: 1.1rem; font-weight: 500; }
        .card-main-metric { text-align: center; padding: 1rem 0; }
        .card-main-metric .metric-label { font-size: 0.8rem; color: #6c757d; text-transform: uppercase; letter-spacing: 0.5px; }
        .card-main-metric .metric-value { font-size: 2.5rem; font-weight: 500; }
        .card-secondary-metrics { display: flex; justify-content: space-around; font-size: 0.8rem; color: #495057; padding-top: 1rem; margin-top: 1rem; border-top: 1px solid #eee; }
        .card-secondary-metrics > div { text-align: center; }
        .note-history-item { border-bottom: 1px solid #eee; padding: 0.75rem 0.25rem; }
        .note-history-item:last-child { border-bottom: 0; }
        .note-meta { font-size: 0.8rem; color: #6c757d; margin-top: 0.5rem; }
        .note-actions { font-size: 0.8rem; }
        .winner-banner { background: linear-gradient(45deg, #fff3cd, #ffeeba); border: 1px solid #ffeeba; color: #664d03; font-size: 1.1rem; }

        @media (max-width: 991.98px) {
            .table-desktop { display: none; }
            .form-filters-container .col-lg-2, .form-filters-container .col-lg-1 { flex: 0 0 auto; width: 48%; margin-bottom: 1rem; }
            .form-filters-container .btn-container { width: 100%; }
        }
        @media (min-width: 992px) {
            .view-mobile-cards { display: none; }
        }
    </style>

<!-- START: Uber UI theme inline (font + tokens + override) -->
<style>
  /* 1) Font Uber Move Text (cartella ../uber_scraping/) */
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextLight.otf") format("opentype");
    font-weight: 300; font-style: normal; font-display: swap;
  }
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextRegular.otf") format("opentype");
    font-weight: 400; font-style: normal; font-display: swap;
  }
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextMedium.otf") format("opentype");
    font-weight: 500; font-style: normal; font-display: swap;
  }
  @font-face {
    font-family: "Uber Move Text";
    src: url("../uber_scraping/UberMoveTextBold.otf") format("opentype");
    font-weight: 700; font-style: normal; font-display: swap;
  }

  /* 2) Design tokens (Uber-like) */
  :root{
    --ub-font-sans: "Uber Move Text", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, system-ui, sans-serif;

    --ub-bg: #ffffff;
    --ub-surface: #ffffff;
    --ub-text: #111111;
    --ub-muted: #6b6f76;
    --ub-border: #e5e7eb;
    --ub-accent: #276EF1;

    --ub-success: #16a34a;
    --ub-warning: #f59e0b;
    --ub-danger:  #dc2626;

    --ub-radius: 10px;
    --ub-shadow: 0 1px 2px rgba(0,0,0,.04);
  }

  /* 3) Tipografia & base */
/* SOSTITUISCI questa regola dentro il blocco Uber UI theme inline */
html, body{
  font-family: var(--ub-font-sans);
  color: var(--ub-text);
  background: var(--ub-bg);
  font-size: 0.9rem;   /* ↓ riduzione globale, applicata dopo Bootstrap */
}
body {
  display:flex; align-items:center; justify-content:center;
  min-height: 100dvh; height:auto; overflow:auto; background:#f4f7f6;
  font-family: "Uber Move Text", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, system-ui, sans-serif;
  font-size: 0.9rem;  /* ↓ allinea il login al resto */
}
  h1{ font-weight:700; font-size:28px; line-height:1.25; margin-bottom:.75rem; }
  h2{ font-weight:700; font-size:22px; line-height:1.25; margin-bottom:.75rem; }
  h3{ font-weight:600; font-size:18px; line-height:1.3;  margin-bottom:.5rem; }
  .text-muted{ color: var(--ub-muted) !important; }

  /* 4) Cards & contenitori */
  .card{
    border: 1px solid var(--ub-border) !important;
    border-radius: var(--ub-radius) !important;
    box-shadow: var(--ub-shadow);
    background: var(--ub-surface);
  }
  .card-header{
    background: #fafafa !important;
    border-bottom: 1px solid var(--ub-border) !important;
    font-weight: 600;
  }

  /* 5) Tabelle (flat, dense, enterprise) */
  .table{
    --bs-table-striped-bg: #fafafa;
    --bs-table-striped-color: var(--ub-text);
    --bs-table-hover-bg: #f5f6f7;
    border-color: var(--ub-border);
  }
  .table thead th{
    background: #f5f6f7 !important;
    color: var(--ub-text);
    border-bottom: 1px solid var(--ub-border) !important;
    text-transform: none;
    font-weight: 600;
    letter-spacing: .1px;
  }
  .table td, .table th{
    padding: .6rem .75rem;
    border-color: var(--ub-border);
  }
  .primary-metric{ font-weight:600; } /* meno bold “gridato” */

  /* 6) Badge, pill e tier (più sobri) */
  .badge{
    border-radius: 999px;
    padding: .35em .7em;
    font-weight: 500;
  }
  .tier-badge{
    border: 1px solid var(--ub-border);
    background: #f7f7f8;
  }

  /* 7) Progress (flat) */
  .progress{
    background: #f1f3f5;
    border-radius: 999px;
    border: 1px solid var(--ub-border);
  }
  .progress-bar.bg-warning{ background: var(--ub-warning) !important; color:#111; }
  .progress-bar.bg-primary{ background: var(--ub-accent) !important; }

  /* 8) Buttons (primario nero, secondario neutro) */
  .btn{
    border-radius: 8px;
    font-weight: 500;
  }
  .btn-primary{
    background: #111 !important;
    border-color: #111 !important;
  }
  .btn-primary:hover{ background:#000 !important; border-color:#000 !important; }
  .btn-outline-primary{
    color:#111 !important;
    border-color: var(--ub-border) !important;
    background:#fff !important;
  }
  .btn-outline-primary:hover{
    background:#f7f7f8 !important;
    border-color:#dfe3e6 !important;
    color:#111 !important;
  }

  /* 9) Stati punteggio (meno saturi ma chiari) */
  .points-positive{ color: var(--ub-success) !important; font-weight:600; }
  .points-negative{ color: var(--ub-danger)  !important; font-weight:600; }

  /* 10) Modali (header asciutto) */
  .modal-content{
    border-radius: var(--ub-radius);
    border: 1px solid var(--ub-border);
  }
  .modal-header{
    border-bottom: 1px solid var(--ub-border);
  }

  /* 11) Winner banner più sobrio */
  .winner-banner{
    background:#fff7e6;
    border-color:#ffe2b3;
    color:#7a5300;
  }

  /* 12) Hover righe/carte (sobrio) */
  .driver-row-clickable:hover{ background:#f5f6f7 !important; }
  .driver-card{ border-left: 1px solid var(--ub-border); }

  /* 13) Podium border (più sottile) */
  .podium-gold{    border-left: 3px solid #f59e0b; }
  .podium-silver{  border-left: 3px solid #9ca3af; }
  .podium-bronze{  border-left: 3px solid #b7791f; }
  .card-podium-gold{   border-left-color:#f59e0b; }
  .card-podium-silver{ border-left-color:#9ca3af; }
  .card-podium-bronze{ border-left-color:#b7791f; }

  /* 14) Widget Goals: tipografia e colori coerenti */
  .ugw-card{ border-radius: var(--ub-radius); border-color: var(--ub-border); box-shadow: var(--ub-shadow); }
  .ugw-title{ font-weight:700; }
  .ugw-sub{ color: var(--ub-muted); }
  .ugw-bar-wrap{ border-color: var(--ub-border); }
  .ugw-mark{ background:#222; opacity:.2; }
  .ugw-pct-inbar{ color:#0f172a; }

  /* 15) Tooltip (Bootstrap) più puliti */
  .tooltip-inner{ background:#111; color:#fff; font-weight:500; }
  .tooltip.bs-tooltip-top .tooltip-arrow::before{ border-top-color:#111 !important; }
</style>
<!-- END: Uber UI theme inline (font + tokens + override) -->

</head>
<body>
<!-- Overlay per bloccare landscape su mobile -->
<div class="orientation-guard" id="orientationGuard" aria-hidden="true">
  <div class="orientation-guard__panel" role="dialog" aria-live="polite">
    <span class="orientation-guard__emoji">🔄</span>
    Ruota il dispositivo in verticale per continuare.
  </div>
</div>

<script>
(function () {
  // Standalone (A2HS/PWA): padding safe-area
  var isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
  if (isStandalone) document.body.classList.add('app-standalone');

  // Theme-color = bg reale della pagina
  try {
    var bg = getComputedStyle(document.body).backgroundColor || '#f4f7f6';
    var meta = document.querySelector('meta[name="theme-color"]');
    if (!meta) {
      meta = document.createElement('meta');
      meta.setAttribute('name','theme-color');
      document.head.appendChild(meta);
    }
    meta.setAttribute('content', bg);
  } catch(e){}

  // Blocca uso in orizzontale su mobile con overlay
  function updateOrientationLock() {
    var isMobile = Math.max(window.screen.width, window.screen.height) <= 1024
                   || /iPhone|iPad|iPod|Android/i.test(navigator.userAgent);
    var isLandscape = window.matchMedia('(orientation: landscape)').matches;
    document.body.classList.toggle('lock-landscape', isMobile && isLandscape);
    var guard = document.getElementById('orientationGuard');
    if (guard) guard.setAttribute('aria-hidden', !(isMobile && isLandscape));
  }
  window.addEventListener('orientationchange', updateOrientationLock);
  window.addEventListener('resize', updateOrientationLock);
  document.addEventListener('DOMContentLoaded', updateOrientationLock);

  // Disabilita gesture di zoom su iOS
  document.addEventListener('gesturestart', function (e) { e.preventDefault(); }, { passive: false });
  document.addEventListener('dblclick', function (e) { e.preventDefault(); }, { passive: false });
})();
</script>

<div class="container">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <img src="UBER.png" width="150px" alt="Logo Uber">
        <div class="text-end">
            <span class="d-block">
                Benvenuto, <strong><?= htmlspecialchars(
                    $_SESSION["user_nome_completo2"]
                ) ?></strong>
            </span>
            <small class="text-muted">Ruolo: <?= htmlspecialchars(
                $_SESSION["user_ruolo"]
            ) ?></small>
            <!-- START: Logout inline (POST sulla stessa pagina) -->
<form method="POST" action="" class="d-inline">
  <input type="hidden" name="action" value="logout">
  <button type="submit" class="btn btn-sm btn-outline-danger ms-2">Logout</button>
</form>
<!-- END: Logout inline -->

        </div>
    </div>
    
    <h2 class="mb-4"><?= htmlspecialchars($t["main_header"]) ?></h2>

    <?php if ($winner_yesterday): ?>
    <div class="alert winner-banner text-center p-3 mb-4">
        🏅🏅🐔 🍲 <strong>Winner Winner Chicken Dinner di Ieri:</strong>
        <strong><?= htmlspecialchars(
            $winner_yesterday["nome"]
        ) ?></strong> con <strong><?= number_format(
    $winner_yesterday["importo"],
    2,
    ",",
    "."
) ?> €/ora</strong>!
    </div>
    <?php endif; ?>

    <div class="mb-4 p-3 bg-white rounded shadow-sm compact-form">
        <?php if ($_SESSION["user_ruolo"] !== "Autista"): ?>
            <form class="row g-3 align-items-end form-filters-container" method="GET">
                <div class="col-lg-2"><label for="start_date" class="form-label"><?= htmlspecialchars(
                    $t["label_from_date"]
                ) ?></label><input type="date" class="form-control" id="start_date" name="start_date" value="<?= htmlspecialchars(
    $start_date
) ?>"></div>
                <div class="col-lg-2"><label for="end_date" class="form-label"><?= htmlspecialchars(
                    $t["label_to_date"]
                ) ?></label><input type="date" class="form-control" id="end_date" name="end_date" value="<?= htmlspecialchars(
    $end_date
) ?>"></div>
                <div class="col-lg-1"><label for="include_bonus" class="form-label"><?= htmlspecialchars(
                    $t["label_earnings"]
                ) ?></label><select class="form-select" id="include_bonus" name="include_bonus"><option value="yes" <?= $include_bonus ==
"yes"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_with_bonus"]
) ?></option><option value="no" <?= $include_bonus == "no"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_without_bonus"]
) ?></option></select></div>
                <div class="col-lg-2"><label for="tipo_autista" class="form-label"><?= htmlspecialchars(
                    $t["label_driver_type"]
                ) ?></label><select class="form-select" id="tipo_autista" name="tipo_autista"><option value="tutti" <?= $tipo_autista ==
"tutti"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_all"]
) ?></option><option value="solo_uber" <?= $tipo_autista == "solo_uber"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_uber_only"]
) ?></option></select></div>
                <div class="col-lg-1"><label for="filter_turno" class="form-label"><?= htmlspecialchars(
                    $t["label_shift_type"]
                ) ?></label><select class="form-select" id="filter_turno" name="filter_turno"><option value="tutti" <?= $filter_turno ==
"tutti"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_all_shifts"]
) ?></option><option value="mattina" <?= $filter_turno == "mattina"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_morning_only"]
) ?></option><option value="sera" <?= $filter_turno == "sera"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_evening_only"]
) ?></option></select></div>
                <div class="col-lg-1"><label for="apply_bonus" class="form-label"><?= htmlspecialchars(
                    $t["label_apply_bonus"]
                ) ?></label><select class="form-select" id="apply_bonus" name="apply_bonus"><option value="yes" <?= $apply_bonus ==
"yes"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_yes"]
) ?></option><option value="no" <?= $apply_bonus == "no"
    ? "selected"
    : "" ?>><?= htmlspecialchars($t["option_no"]) ?></option></select></div>
                <div class="col-lg-1"><label for="apply_overtime" class="form-label"><?= htmlspecialchars(
                    $t["label_overtime_bonus"]
                ) ?></label><select class="form-select" id="apply_overtime" name="apply_overtime"><option value="yes" <?= $apply_overtime ==
"yes"
    ? "selected"
    : "" ?>><?= htmlspecialchars(
    $t["option_yes"]
) ?></option><option value="no" <?= $apply_overtime == "no"
    ? "selected"
    : "" ?>><?= htmlspecialchars($t["option_no"]) ?></option></select></div>
                <div class="col-lg-1 btn-container"><button class="btn btn-primary w-100" type="submit"><?= htmlspecialchars(
                    $t["button_update"]
                ) ?></button></div>
            </form>
		
		
<?php else:$periodo_corrente = $_GET["periodo"] ?? "ultimo_mese"; ?>
    <div class="d-flex justify-content-center">
        <div class="btn-group" role="group">
            <a href="?periodo=ultimo_mese"
               class="btn <?= $periodo_corrente == "ultimo_mese"
                   ? "btn-primary"
                   : "btn-outline-primary" ?>">
               Ultimo mese
            </a>

            <a href="?periodo=ultimi_3_mesi"
               class="btn <?= $periodo_corrente == "ultimi_3_mesi"
                   ? "btn-primary"
                   : "btn-outline-primary" ?>">
               Ultimi 3 mesi
            </a>

            <a href="?periodo=ultimi_6_mesi"
               class="btn <?= $periodo_corrente == "ultimi_6_mesi"
                   ? "btn-primary"
                   : "btn-outline-primary" ?>">
               Ultimi 6 mesi
            </a>

            <a href="?periodo=da_inizio_anno"
               class="btn <?= $periodo_corrente == "da_inizio_anno"
                   ? "btn-primary"
                   : "btn-outline-primary" ?>">
               Da inizio anno
            </a>
        </div>
    </div>
<?php endif; ?>
    </div>
    <?php if (!empty($winners_history)): ?>
    <div class="card shadow-sm mb-4">
        <div class="card-header">
            <h5 class="mb-0"><?= htmlspecialchars($t["history_title"]) ?></h5>
        </div>
        <div class="card-body p-3">
            <div class="row text-center">
            <?php foreach ($winners_history as $win): ?>
                <div class="col-6 col-md-4 col-lg-2 mb-2">
                    <div class="border rounded p-2">
                        <small class="text-muted d-block"><?= date(
                            "d/m/Y",
                            strtotime($win["giorno"])
                        ) ?></small>
                        <strong><?= htmlspecialchars($win["nome"]) ?></strong>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

<?php
// ===== UBER GOALS CORE (inline minimal) =====
// Definiamo SOLO ciò che serve al widget: gp_week_bounds() e gp_progress_last7_for_idanag()
// + le funzioni/const minime di supporto su cui dipendono.
// Tutto è protetto da guardie function_exists/defined per evitare ridichiarazioni.

if (!defined("UGW_GOALS_INLINE")) {
    define("UGW_GOALS_INLINE", true);

    // --- Costanti minime necessarie ---
    if (!defined("UBER_STATS_TABLE_WITH_BONUS")) {
        define("UBER_STATS_TABLE_WITH_BONUS", "uber_stats");
    }
    if (!defined("STANDARD_SHIFT_SECONDS")) {
        define("STANDARD_SHIFT_SECONDS", 9 * 3600);
    }
    if (!defined("OVERTIME_MULTIPLIER")) {
        define("OVERTIME_MULTIPLIER", 0.5);
    }
    if (!defined("UNDERTIME_MULTIPLIER")) {
        define("UNDERTIME_MULTIPLIER", 0.25);
    }

    // --- Helpers minimi ---
    if (!function_exists("gp_week_bounds")) {
        function gp_week_bounds(DateTime $ref): array
        {
            $ref->setTimezone(new DateTimeZone("Europe/Rome"));
            $monday = (clone $ref)
                ->modify("monday this week")
                ->setTime(0, 0, 0);
            $sunday = (clone $monday)->modify("+6 days")->setTime(23, 59, 59);
            return [$monday, $sunday];
        }
    }

    if (!function_exists("gp_norm_key")) {
        function gp_norm_key(string $s): string
        {
            return mb_strtoupper(preg_replace("/\s+/u", " ", trim($s)));
        }
    }

    if (!function_exists("pr_parse_importo")) {
        function pr_parse_importo($s): float
        {
            return (float) str_replace(
                [",", "€"],
                [".", ""],
                trim((string) $s)
            );
        }
    }

    // --- Mappature & orari macro (usate per collegare nome → IDANAG e calcolare turno/ore) ---
    if (!function_exists("gp_cognome_to_idanag_map")) {
        function gp_cognome_to_idanag_map(mysqli $db): array
        {
            $map = [];
            $res = $db->query(
                "SELECT IDANAG, COGNOME FROM anagrafica WHERE TIPO='A'"
            );
            while ($r = $res->fetch_assoc()) {
                $c = (string) $r["COGNOME"];
                $pos = mb_strpos($c, "-");
                $puro = $pos !== false ? mb_substr($c, $pos + 1) : $c;
                $map[gp_norm_key($puro)] = (int) $r["IDANAG"];
            }
            return $map;
        }
    }

    if (!function_exists("gp_macro_times_for")) {
        function gp_macro_times_for(
            mysqli $db,
            string $giorno,
            int $idanag
        ): array {
            static $stmt = null;
            if ($stmt === null) {
                $stmt = $db->prepare("
                  SELECT MIN(orauscrim) AS start_time, MAX(oraenrim) AS end_time
                  FROM macro
                  WHERE deleted=0 AND idserv=25 AND datamac=? AND IDANAG=?
                ");
            }
            $stmt->bind_param("si", $giorno, $idanag);
            $stmt->execute();
            $rs = $stmt->get_result();
            $row = $rs->fetch_assoc() ?: [
                "start_time" => null,
                "end_time" => null,
            ];
            return [$row["start_time"], $row["end_time"]];
        }
    }

    // --- Fetch RAW identico alla pagina (SOLO GIORNALIERA, NO MENSILE) ---
    if (!function_exists("pr_fetch_rawdata_identico")) {
        function pr_fetch_rawdata_identico(
            mysqli $db,
            string $dateFrom,
            string $dateTo
        ): array {
            $q =
                "
                SELECT us.giorno, us.nome, us.importo
                FROM " .
                UBER_STATS_TABLE_WITH_BONUS .
                " us
                WHERE us.ferie = 0
                  AND us.importo > 0
                  AND us.giorno BETWEEN ? AND ?
                  AND (UPPER(us.nome) LIKE '%GIORNALIERA%')
                  AND (UPPER(us.nome) NOT LIKE '%MENSILE%')
            ";
            $stmt = $db->prepare($q);
            $stmt->bind_param("ss", $dateFrom, $dateTo);
            $stmt->execute();
            $res = $stmt->get_result();

            $map = gp_cognome_to_idanag_map($db);
            $raw = [];

            while ($row = $res->fetch_assoc()) {
                $nome = trim((string) $row["nome"]);
                if (
                    $nome === "" ||
                    preg_match('/^\s*MEDIA\s+GIORNALIERA\s*$/i', $nome)
                ) {
                    continue;
                }

                $surname = mb_strtoupper(trim(strtok($nome, " ")));
                $idanag = $map[$surname] ?? null;

                $importo = pr_parse_importo($row["importo"]);
                $start_time = null;
                $end_time = null;

                if ($idanag) {
                    [$start_time, $end_time] = gp_macro_times_for(
                        $db,
                        $row["giorno"],
                        (int) $idanag
                    );
                }

                // Usa determine_shift() definita in pagina
                $turno = determine_shift($start_time);

                $raw[] = [
                    "giorno" => $row["giorno"],
                    "nome" => $nome,
                    "importo" => $importo,
                    "start_time" => $start_time,
                    "end_time" => $end_time,
                    "turno" => $turno,
                ];
            }
            $stmt->close();
            return $raw;
        }
    }

    // --- Score per giorno (media per turno + bonus posizionale classico) ---
    if (!function_exists("pr_compute_day_scores_identico")) {
        function pr_compute_day_scores_identico(
            array $rows,
            string $apply_bonus = "yes"
        ): array {
            $byDay = [];
            foreach ($rows as $r) {
                $byDay[$r["giorno"]][] = $r;
            }
            $out = [];
            foreach ($byDay as $giorno => $groupRows) {
                $matt = array_filter(
                    $groupRows,
                    fn($r) => $r["turno"] === ShiftConstants::MORNING
                );
                $sera = array_filter(
                    $groupRows,
                    fn($r) => $r["turno"] === ShiftConstants::EVENING
                );

                $process = function ($group, $avg, $apply_bonus_flag) {
                    $res = [];
                    $n = count($group);
                    if ($n === 0) {
                        return [];
                    }
                    usort(
                        $group,
                        fn($a, $b) => $b["importo"] <=> $a["importo"]
                    );
                    $valoreBonus = 0;
                    if ($apply_bonus_flag === "yes" && $n >= 3) {
                        $valoreBonus =
                            ($group[0]["importo"] - $group[$n - 1]["importo"]) *
                            0.1;
                    }
                    foreach ($group as $rank => $a) {
                        $p_perf =
                            $avg > 0 ? ($a["importo"] / $avg - 1) * 100 : 0;
                        $p_bonus = 0;
                        if ($apply_bonus_flag === "yes" && $n >= 3) {
                            if ($rank === 0) {
                                $p_bonus = $valoreBonus;
                            } elseif ($rank === $n - 1) {
                                $p_bonus = -$valoreBonus;
                            }
                        }
                        $overtime = 0;
                        $undertime = 0;
                        if (
                            !empty($a["start_time"]) &&
                            !empty($a["end_time"])
                        ) {
                            $s = strtotime($a["start_time"]);
                            $e = strtotime($a["end_time"]);
                            if ($e > $s) {
                                $d = $e - $s;
                                if ($d > STANDARD_SHIFT_SECONDS) {
                                    $overtime =
                                        ($d - STANDARD_SHIFT_SECONDS) / 3600;
                                } elseif ($d < STANDARD_SHIFT_SECONDS) {
                                    $undertime =
                                        (STANDARD_SHIFT_SECONDS - $d) / 3600;
                                }
                            }
                        }
                        $res[$a["nome"]][] = [
                            "giorno" => $a["giorno"],
                            "turno" => $a["turno"],
                            "incasso" => $a["importo"],
                            "media_turno" => $avg,
                            "punti_giorno" => $p_perf + $p_bonus,
                            "overtime_h" => $overtime,
                            "undertime_h" => $undertime,
                        ];
                    }
                    return $res;
                };

                $avgM = !empty($matt)
                    ? array_sum(array_column($matt, "importo")) / count($matt)
                    : 0;
                $avgS = !empty($sera)
                    ? array_sum(array_column($sera, "importo")) / count($sera)
                    : 0;
                $rM = !empty($matt) ? $process($matt, $avgM, $apply_bonus) : [];
                $rS = !empty($sera) ? $process($sera, $avgS, $apply_bonus) : [];
                $merged = array_merge_recursive($rM, $rS);
                foreach ($merged as $nome => $rowsN) {
                    if (isset($out[$nome])) {
                        $out[$nome] = array_merge($out[$nome], $rowsN);
                    } else {
                        $out[$nome] = $rowsN;
                    }
                }
            }
            return $out;
        }
    }

    // --- Aggregazione (media punti + overtime/undertime) ---
    if (!function_exists("pr_aggregate_identico")) {
        function pr_aggregate_identico(
            array $perName,
            string $target,
            bool $apply_overtime = true
        ): array {
            if (!isset($perName[$target]) || empty($perName[$target])) {
                return [
                    "days" => [],
                    "n" => 0,
                    "media_punti" => 0.0,
                    "eurh" => 0.0,
                ];
            }
            $rows = $perName[$target];
            $n = count($rows);
            $eurh = array_sum(array_column($rows, "incasso")) / $n;
            $media_perf = array_sum(array_column($rows, "punti_giorno")) / $n;

            $media_finale = $media_perf;
            if ($apply_overtime) {
                $avg_ot = array_sum(array_column($rows, "overtime_h")) / $n;
                $avg_ut = array_sum(array_column($rows, "undertime_h")) / $n;
                $media_finale +=
                    $avg_ot * OVERTIME_MULTIPLIER -
                    $avg_ut * UNDERTIME_MULTIPLIER;
            }
            return [
                "days" => array_column($rows, "giorno"),
                "n" => $n,
                "media_punti" => $media_finale,
                "eurh" => $eurh,
            ];
        }
    }

    // --- Cache annuale (ridotta) ---
    if (!function_exists("gp_build_year_cache")) {
        function gp_build_year_cache(mysqli $db): array
        {
            $from = (new DateTime("today", new DateTimeZone("Europe/Rome")))
                ->modify("-365 days")
                ->format("Y-m-d");
            $to = (new DateTime(
                "today",
                new DateTimeZone("Europe/Rome")
            ))->format("Y-m-d");
            $raw = pr_fetch_rawdata_identico($db, $from, $to);

            $byDay = [];
            foreach ($raw as $r) {
                $byDay[$r["giorno"]][] = $r;
            }
            krsort($byDay);

            $byDayProc = []; // giorno => [ nome => rowsCalcolate ]
            foreach ($byDay as $g => $rowsDay) {
                $byDayProc[$g] = pr_compute_day_scores_identico(
                    $rowsDay,
                    "yes"
                ); // bonus ON
            }

            return ["byDayProc" => $byDayProc];
        }
    }

    // --- Progress ultimi 7 turni (IDANAG) dalla cache ---
    if (!function_exists("gp_progress_last7_for_idanag_from_cache")) {
        function gp_progress_last7_for_idanag_from_cache(
            mysqli $db,
            int $idanag,
            array $cache
        ): array {
            $res = $db->query(
                "SELECT COGNOME FROM anagrafica WHERE IDANAG=" .
                    (int) $idanag .
                    " LIMIT 1"
            );
            if (!$res || !$res->num_rows) {
                return [
                    "media_punti" => 0.0,
                    "eurh" => 0.0,
                    "n" => 0,
                    "days" => [],
                ];
            }
            $c = (string) $res->fetch_assoc()["COGNOME"];
            $pos = mb_strpos($c, "-");
            $cognome_puro = $pos !== false ? mb_substr($c, $pos + 1) : $c;
            $targetUpper = gp_norm_key($cognome_puro . " GIORNALIERA");

            $picked = [];
            foreach ($cache["byDayProc"] as $g => $proc) {
                foreach ($proc as $name => $arr) {
                    if (gp_norm_key($name) === $targetUpper) {
                        $picked[$g] = [$name => $arr];
                        break;
                    }
                }
                if (count($picked) >= 7) {
                    break;
                }
            }
            if (empty($picked)) {
                return [
                    "media_punti" => 0.0,
                    "eurh" => 0.0,
                    "n" => 0,
                    "days" => [],
                ];
            }

            $firstDay = reset($picked);
            $realName = (string) array_key_first($firstDay);
            $allRows = [];
            foreach ($picked as $oneDay) {
                $rowsForName = reset($oneDay);
                $allRows = array_merge($allRows, $rowsForName);
            }
            $merged = [$realName => $allRows];

            $agg = pr_aggregate_identico($merged, $realName, true);
            $agg["n"] = count($merged[$realName]);
            $agg["days"] = array_keys($picked);
            return $agg;
        }
    }

    if (!function_exists("gp_progress_last7_for_idanag")) {
        function gp_progress_last7_for_idanag(mysqli $db, int $idanag): array
        {
            $cache = gp_build_year_cache($db);
            return gp_progress_last7_for_idanag_from_cache(
                $db,
                $idanag,
                $cache
            );
        }
    }
}
// ===== /UBER GOALS CORE (inline minimal) =====


if (!function_exists("w_it_points")) {
    function w_it_points(float $v): string
    {
        return number_format($v, 2, ",", ".");
    }
}
if (!function_exists("w_it_money")) {
    function w_it_money(float $v): string
    {
        return number_format($v, 2, ",", ".");
    }
}


if (!function_exists("w_current_user")) {
    function w_current_user(mysqli $db): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $idanag = null;
        $username = null;

        foreach (["IDANAG", "idanag", "id_anag", "user_idanag"] as $k) {
            if (!empty($_SESSION[$k])) {
                $idanag = (int) $_SESSION[$k];
                break;
            }
        }
        if ($idanag === null) {
            foreach (["username", "user", "login", "user_username"] as $k) {
                if (!empty($_SESSION[$k])) {
                    $username = (string) $_SESSION[$k];
                    break;
                }
            }
        }
        if ($idanag === null && $username === null) {
            return [0, "?"];
        }

        if ($idanag !== null) {
            $sql =
                "SELECT IDANAG, TIPO FROM anagrafica WHERE IDANAG = ? LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->bind_param("i", $idanag);
        } else {
            $sql =
                "SELECT IDANAG, TIPO FROM anagrafica WHERE username = ? LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->bind_param("s", $username);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && $res->num_rows > 0) {
            $r = $res->fetch_assoc();
            return [(int) $r["IDANAG"], (string) $r["TIPO"]];
        }
        return [0, "?"];
    }
}


if (!function_exists("w_percent_from_baseline_target")) {
    function w_percent_from_baseline_target(
        float $baseline,
        float $target,
        float $progress
    ): float {
        $den = $target - $baseline;
        if (abs($den) < 1e-4) {
            $den = $den >= 0 ? 0.1 : -0.1;
        } // evita divisione per 0
        return (($progress - $baseline) / $den) * 100.0;
    }
}

/**
 * Render del widget (ritorna HTML).
 * $idanag opzionale: se null → sessione; se >0 → forza quell’autista (utile da admin).
 * Cache in sessione 15 minuti per evitare ricalcoli.
 */
if (!function_exists("render_uber_goal_widget")) {
    function render_uber_goal_widget(mysqli $db, ?int $idanag = null): string
    {
        // Utente corrente (TIPO serve per gating)
        [$currId, $tipo] = w_current_user($db);

        $explicitIdPassed =
            func_num_args() >= 2 && $idanag !== null && $idanag > 0;
        if ($idanag === null || $idanag <= 0) {
            $idanag = $currId;
        }

        $isPreview = isset($_GET["ugw_preview"]) && $_GET["ugw_preview"] == "1";

        // Gate:
        // - normale: TIPO='A' (autista)
        // - se passato ID esplicito o preview: consenti
        $canRender = $tipo === "A" || $explicitIdPassed || $isPreview;
        if ($idanag <= 0 || !$canRender) {
            return "";
        }

        // Settimana corrente (Europe/Rome)
        $today = new DateTime("now", new DateTimeZone("Europe/Rome"));
        if (
            !function_exists("gp_week_bounds") ||
            !function_exists("gp_progress_last7_for_idanag")
        ) {
            // Funzioni mancanti: non possiamo calcolare → non mostrare widget
            return "";
        }
        [$weekStart, $weekEnd] = gp_week_bounds($today);

        // Cache 15'
        $cacheLifetimeSeconds = 900;
        $cacheKey = "ugw_cache_" . $idanag . "_" . $weekStart->format("Y-W");
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        if (
            isset($_SESSION[$cacheKey]) &&
            time() - $_SESSION[$cacheKey]["timestamp"] < $cacheLifetimeSeconds
        ) {
            $cached = $_SESSION[$cacheKey]["data"];
            $g = $cached["goal"];
            $snap = $cached["progress"];
        } else {
            // Obiettivo attivo della settimana
            $sd = $weekStart->format("Y-m-d");
            $ed = $weekEnd->format("Y-m-d");
            $stmt = $db->prepare("
                SELECT id, baseline_value, target_value, unit_label
                FROM uber_goals_personali
                WHERE idanag=? AND status='active' AND metric='media_punti'
                  AND start_date=? AND end_date=?
                LIMIT 1
            ");
            $stmt->bind_param("iss", $idanag, $sd, $ed);
            $stmt->execute();
            $res = $stmt->get_result();
            if (!$res || !$res->num_rows) {
                return "";
            }
            $g = $res->fetch_assoc();

            // Progresso reale (ultimi 7 turni)
            $snap = gp_progress_last7_for_idanag($db, $idanag);

            $_SESSION[$cacheKey] = [
                "timestamp" => time(),
                "data" => ["goal" => $g, "progress" => $snap],
            ];
        }

        $baseline = (float) $g["baseline_value"];
        $target = (float) $g["target_value"];
        $progress = (float) $snap["media_punti"];
        $eurh = (float) $snap["eurh"];

        $pct = w_percent_from_baseline_target($baseline, $target, $progress);
        $pctClamped = max(-100, min(200, $pct));
        $leftWidth = $pctClamped < 0 ? abs($pctClamped) : 0;
        $rightWidth = $pctClamped > 0 ? $pctClamped : 0;
        $pctLabelText = number_format($pct, 1, ",", "");

        $barClassRight = $pct > 100 ? "pos" : "mid";
        $barClassLeft = $pct < 0 ? "neg" : "";
        $deadline = $weekEnd->format("d/m");

        ob_start();
        ?>
        <style>
          .ugw-card{border-radius:16px;border:1px solid #e6e6e6;padding:16px;background:#fff;box-shadow:0 2px 10px rgba(0,0,0,.05);margin-bottom:16px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,"Helvetica Neue",sans-serif}
          .ugw-title{font-size:18px;font-weight:700;margin:0 0 6px;display:flex;align-items:center;gap:8px}
          .ugw-sub{color:#666;font-size:13px;margin-bottom:12px}
          .ugw-legend{display:flex;gap:12px;font-size:13px;margin-top:8px;color:#444;flex-wrap:wrap}
          .ugw-legend b{font-weight:700}
          .ugw-bar-wrap{position:relative;background:#f5f5f7;border-radius:12px;height:22px;overflow:hidden;display:grid;grid-template-columns:1fr 1fr;border:1px solid #eee}
          .ugw-bar-left,.ugw-bar-right{height:100%}
          .ugw-bar-left.neg{background:linear-gradient(90deg,#ffb3b3,#ff7f7f)}
          .ugw-bar-right.mid{background:linear-gradient(90deg,#c9d8ff,#6f9bff)}
          .ugw-bar-right.pos{background:linear-gradient(90deg,#baf7c0,#5ddc72)}
          .ugw-mark{position:absolute;top:-6px;width:2px;height:34px;background:#222;opacity:.22}
          .ugw-mark.baseline{left:50%}
          .ugw-mark.target{left:calc(50% + 50%);opacity:.16}
          .ugw-pct-inbar{position:absolute;top:50%;transform:translate(-50%,-50%);font-size:12px;line-height:1;font-weight:700;color:#102a43;text-shadow:0 1px 0 rgba(255,255,255,.55);pointer-events:none;white-space:nowrap;padding:0 4px;border-radius:4px}
          .ugw-pct-inbar.small{font-size:11px}
          .ugw-pct{font-size:12px;color:#333;margin-top:6px}
          .ugw-pill{background:#f0f3ff;color:#2e4ecc;padding:2px 8px;border-radius:999px;font-size:12px}
        </style>

        <div class="ugw-card" role="region" aria-label="Obiettivo personale Uber">
          <div class="ugw-title">🎯 Il tuo Obiettivo Attuale <span class="ugw-pill">scade il <?= htmlspecialchars(
              $deadline
          ) ?></span></div>
          <div class="ugw-sub">Media Punti · barra continua (può andare in negativo e oltre il 100%)</div>

          <div class="ugw-bar-wrap" aria-label="Barra di progresso obiettivo">
            <div class="ugw-bar-left <?= htmlspecialchars(
                $barClassLeft
            ) ?>"  style="width: <?= max(0, $leftWidth) ?>%; justify-self:end;"></div>
            <div class="ugw-bar-right <?= htmlspecialchars(
                $barClassRight
            ) ?>" style="width: <?= max(0, $rightWidth) ?>%;"></div>

            <?php if ($pct == 0): ?>
              <div class="ugw-pct-inbar" style="left: 50%;">0,0%</div>
            <?php elseif ($pct < 0): ?>
              <?php
              $negCenter = max(5, min(50, 50 - $leftWidth / 2));
              $small = $leftWidth < 6 ? " small" : "";
              ?>
              <div class="ugw-pct-inbar<?= $small ?>" style="left: <?= $negCenter ?>%;"><?= htmlspecialchars(
    $pctLabelText
) ?>%</div>
            <?php else: ?>
              <?php
              $posCenter = max(50, min(95, 50 + $rightWidth / 2));
              $small = $rightWidth < 6 ? " small" : "";
              ?>
              <div class="ugw-pct-inbar<?= $small ?>" style="left: <?= $posCenter ?>%;"><?= htmlspecialchars(
    $pctLabelText
) ?>%</div>
            <?php endif; ?>

            <div class="ugw-mark baseline" title="Baseline (0%)"></div>
            <div class="ugw-mark target"   title="Target (+100%)"></div>
          </div>

          <div class="ugw-legend">
            <div>📊 <b>Ultimi 7 turni (progress):</b> <?= w_it_points(
                $progress
            ) ?> pt</div>
            <div>🎯 <b>Target settimanale:</b> <?= w_it_points(
                $target
            ) ?> pt</div>
            <div>🧭 <b>Baseline:</b> <?= w_it_points($baseline) ?> pt</div>
            <div>💶 <b>Incasso medio (€/h):</b> <?= w_it_money($eurh) ?></div>
          </div>

          <div class="ugw-pct">Avanzamento relativo: <b><?= htmlspecialchars(
              number_format($pct, 1, ",", "")
          ) ?>%</b> (0% = baseline, 100% = target)</div>
        </div>
        <?php return ob_get_clean();
    }
}
// ===== /UBER GOALS WIDGET — INLINE =====
echo render_uber_goal_widget($connessione, $_SESSION["user_idanag"]);

// forzo l'ID
?>
<div class="card shadow-sm">
    <div class="card-header"><h4 class="mb-0"><?= sprintf(
        $t["card_header_final_ranking"],
        date("d/m/Y", strtotime($start_date)),
        date("d/m/Y", strtotime($end_effettiva))
    ) ?></h4></div>
    <div class="card-body p-0 p-lg-0">
		
		<div class="table-responsive table-desktop">
    <table class="table table-striped table-hover mb-0">
        <thead class="table-dark">
            <tr>
                <th rowspan="2" class="align-middle" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
                    $t["tooltip_rank"]
                ) ?>"><?= htmlspecialchars($t["th_rank"]) ?></th>
                <th rowspan="2" class="align-middle"><?= htmlspecialchars(
                    $t["th_driver_name"]
                ) ?></th>
                <th rowspan="2" class="align-middle" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
                    $t["tooltip_area_performance"]
                ) ?>"><?= htmlspecialchars($t["th_area_performance"]) ?></th>
                <th rowspan="2" class="align-middle" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
                    $t["tooltip_avg_points"]
                ) ?>"><?= htmlspecialchars($t["th_avg_points"]) ?></th>
                <th rowspan="2" class="align-middle" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
                    $t["tooltip_hourly_rate"]
                ) ?>"><?= htmlspecialchars($t["th_hourly_rate"]) ?></th>
                <th rowspan="2" class="align-middle" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
                    $t["tooltip_shift_distribution"]
                ) ?>"><?= htmlspecialchars($t["th_shift_distribution"]) ?></th>
                <?php if (
                    $apply_bonus == "yes"
                ): ?><th colspan="2" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
    $t["tooltip_position_points"]
) ?>">Punti Posizione</th><?php endif; ?>
                <?php if (
                    $apply_overtime == "yes"
                ): ?><th colspan="2" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
    $t["tooltip_shift_hours_points"]
) ?>">Punti Ore Turno</th><?php endif; ?>
                <th rowspan="2" class="align-middle" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
                    $t["tooltip_total_points"]
                ) ?>"><?= htmlspecialchars($t["th_total_points"]) ?></th>
                <th rowspan="2" class="align-middle" data-bs-toggle="tooltip" title="<?= htmlspecialchars(
                    $t["tooltip_days_tracked"]
                ) ?>"><?= htmlspecialchars($t["th_days_tracked"]) ?></th>
                <?php if (
                    $_SESSION["user_ruolo"] !== "Autista"
                ): ?><th rowspan="2" class="align-middle"><?= htmlspecialchars(
    $t["th_notes"]
) ?></th><?php endif; ?>
            </tr>
            <tr>
                <?php if ($apply_bonus == "yes"): ?><th><?= htmlspecialchars(
    $t["th_bonus_first"]
) ?></th><th><?= htmlspecialchars($t["th_bonus_last"]) ?></th><?php endif; ?>
                <?php if ($apply_overtime == "yes"): ?><th><?= htmlspecialchars(
    $t["th_overtime_pts"]
) ?></th><th><?= htmlspecialchars($t["th_undertime_pts"]) ?></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($finalScores)): ?>
                <tr><td colspan="<?= 9 +
                    ($apply_bonus == "yes" ? 2 : 0) +
                    ($apply_overtime == "yes"
                        ? 2
                        : 0) ?>" class="p-4"><?= htmlspecialchars(
    $t["no_data_message"]
) ?></td></tr>
            <?php else: ?>
                <?php foreach ($finalScores as $index => $score):

                    $rank = $index + 1;
                    $podiumClass =
                        $rank === 1
                            ? "podium-gold"
                            : ($rank === 2
                                ? "podium-silver"
                                : ($rank === 3
                                    ? "podium-bronze"
                                    : ""));
                    $avgPointsClass =
                        $score["media_punti"] >= 0
                            ? "points-positive"
                            : "points-negative";
                    $pointsClass =
                        $score["punti_totali"] >= 0
                            ? "points-positive"
                            : "points-negative";
                    $tierInfo = getDriverTierInfo($score["media_punti"], $t);
                    $is_clickable =
                        $_SESSION["user_ruolo"] !== "Autista" ||
                        $autista_cognome ===
                            strtoupper(explode(" ", $score["nome_report"])[0]);
                    $row_class = $is_clickable ? "driver-row-clickable" : "";
                    $driver_id = $autisti_id_map[$score["nome_report"]] ?? 0;
                    ?>
                    <tr class="<?= $podiumClass ?>" <?php if (
    !empty($isAutista) &&
    (int) $driver_id === (int) $myIdanag
): ?>id="my-rank-desktop" aria-current="true"<?php endif; ?>>

						
                        <td class="<?= $row_class ?>" <?php if (
    $is_clickable
): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><h4><?= $rank ?></h4></td>
                        <td class="<?= $row_class ?> text-start ps-3" <?php if (
     $is_clickable
 ): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= htmlspecialchars($score["display_name"]) ?></td>
                        <td class="<?= $row_class ?>" <?php if (
    $is_clickable
): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><span class="badge tier-badge <?= htmlspecialchars(
    $tierInfo["class"]
) ?>"><?= htmlspecialchars($tierInfo["icon"]) ?> <?= htmlspecialchars(
     $tierInfo["name"]
 ) ?></span></td>
                        <td class="<?= $row_class ?> <?= $avgPointsClass ?> primary-metric" <?php if (
     $is_clickable
 ): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= number_format(
    $score["media_punti"],
    2,
    ",",
    "."
) ?></td>
                        <td class="<?= $row_class ?>" <?php if (
    $is_clickable
): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><strong><?= number_format(
    $score["media_incasso_orario"],
    2,
    ",",
    "."
) ?> €</strong></td>
                        <td class="<?= $row_class ?>" <?php if (
    $is_clickable
): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>>
                            <div class="d-flex justify-content-center align-items-center" title="<?= $score[
                                "distribuzione_turni"
                            ]["mattina"] ?>% Mattina / <?= $score[
    "distribuzione_turni"
]["sera"] ?>% Sera">
                                <div class="progress" style="width: 100px; height: 1.2rem;">
                                    <div class="progress-bar bg-warning text-dark" role="progressbar" style="width: <?= $score[
                                        "distribuzione_turni"
                                    ]["mattina"] ?>%" aria-valuenow="<?= $score[
    "distribuzione_turni"
]["mattina"] ?>" aria-valuemin="0" aria-valuemax="100">☀️</div>
                                    <div class="progress-bar bg-primary" role="progressbar" style="width: <?= $score[
                                        "distribuzione_turni"
                                    ]["sera"] ?>%" aria-valuenow="<?= $score[
    "distribuzione_turni"
]["sera"] ?>" aria-valuemin="0" aria-valuemax="100">🌙</div>
                                </div>
                            </div>
                        </td>
                        <?php if ($apply_bonus == "yes"): ?>
                            <td class="<?= $row_class ?> points-positive" <?php if (
     $is_clickable
 ): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= $score["avg_bonus_first"] > 0
    ? number_format($score["avg_bonus_first"], 2, ",", ".")
    : "-" ?></td>
                            <td class="<?= $row_class ?> points-negative" <?php if (
     $is_clickable
 ): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= $score["avg_bonus_last"] < 0
    ? number_format($score["avg_bonus_last"], 2, ",", ".")
    : "-" ?></td>
                        <?php endif; ?>
                        <?php if ($apply_overtime == "yes"): ?>
                            <td class="<?= $row_class ?> points-positive" <?php if (
     $is_clickable
 ): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= $score["avg_overtime_points"] > 0
    ? number_format($score["avg_overtime_points"], 2, ",", ".")
    : "-" ?></td>
                            <td class="<?= $row_class ?> points-negative" <?php if (
     $is_clickable
 ): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= $score["avg_undertime_points"] < 0
    ? number_format($score["avg_undertime_points"], 2, ",", ".")
    : "-" ?></td>
                        <?php endif; ?>
                        <td class="<?= $row_class ?> <?= $pointsClass ?>" <?php if (
    $is_clickable
): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= number_format(
    $score["punti_totali"],
    2,
    ",",
    "."
) ?></td>
                        <td class="<?= $row_class ?>" <?php if (
    $is_clickable
): ?>data-bs-toggle="modal" data-bs-target="#detailsModal" data-driver-name="<?= htmlspecialchars(
    $score["nome_report"]
) ?>"<?php endif; ?>><?= $score["giorni_lavorati"] ?></td>
                        <?php if ($_SESSION["user_ruolo"] !== "Autista"): ?>
                        <td><button class="btn btn-sm btn-outline-secondary btn-note" data-bs-toggle="modal" data-bs-target="#notesModal" data-driver-id="<?= $driver_id ?>" data-driver-name="<?= htmlspecialchars(
    $score["display_name"]
) ?>">✍️</button></td>
                        <?php endif; ?>
                    </tr>
                <?php
                endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<!-- Fix iOS PWA: ingrandisci target della X e rispetta la safe-area in alto -->
<style>
  
  .modal .btn-close {
    width: 44px;
    height: 44px;
    padding: 0;
  }
  .modal .btn-close::after {
    content: "";
    position: absolute;
    inset: -6px;
  }
  /* Safe-area notch/top su iOS PWA */
  @supports (padding: env(safe-area-inset-top)) {
    .modal .modal-header {
      padding-top: calc(env(safe-area-inset-top) + 0.5rem);
    }
  }
  @supports (padding: constant(safe-area-inset-top)) {
    .modal .modal-header {
      padding-top: calc(constant(safe-area-inset-top) + 0.5rem);
    }
  }

  
  .primary-metric {
    font-size: 1.6rem;   
    font-weight: 700;    
    text-align: center;  
    display: block;
    margin-top: 0.25rem;
    margin-bottom: 0.5rem;
  }
</style>

<div class="view-mobile-cards p-2">
    <?php
    $isAutista = isset($isAutista)
        ? $isAutista
        : isset($_SESSION["user_ruolo"]) &&
            $_SESSION["user_ruolo"] === "Autista";
    $myIdanag = isset($myIdanag)
        ? (int) $myIdanag
        : (isset($_SESSION["user_idanag"])
            ? (int) $_SESSION["user_idanag"]
            : 0);
    ?>

    <?php if (empty($finalScores)): ?>
        <p class="p-4 text-center"><?= htmlspecialchars(
            $t["no_data_message"] ?? "Nessun dato disponibile"
        ) ?></p>
    <?php else: ?>
        <?php foreach ($finalScores as $index => $score):

            $rank = $index + 1;
            $podiumClass =
                $rank === 1
                    ? "card-podium-gold"
                    : ($rank === 2
                        ? "card-podium-silver"
                        : ($rank === 3
                            ? "card-podium-bronze"
                            : ""));
            $avgPointsClass =
                $score["media_punti"] >= 0
                    ? "points-positive"
                    : "points-negative";
            $tierInfo = getDriverTierInfo($score["media_punti"], $t);
            $driver_id = isset($autisti_id_map[$score["nome_report"]])
                ? (int) $autisti_id_map[$score["nome_report"]]
                : 0;
            $driver_name_display = trim(
                $score["display_name"] ?: $score["nome_report"]
            );
            $driver_name_for_modal = $score["nome_report"];
            $user_is_admin =
                isset($_SESSION["user_ruolo"]) &&
                $_SESSION["user_ruolo"] !== "Autista";
            $can_click =
                $user_is_admin || ($isAutista && $driver_id === $myIdanag);
            $click_classes = $can_click
                ? "driver-card-clickable driver-row-clickable"
                : "";
            ?>
        <div class="driver-card <?= $podiumClass ?>"
             <?php if ($isAutista && $driver_id === $myIdanag): ?>
                 id="my-rank-mobile" aria-current="true"
             <?php endif; ?>
        >
            <div class="<?= $click_classes ?>"
                 <?php if ($can_click): ?>
                     data-bs-toggle="modal"
                     data-bs-target="#detailsModal"
                     data-driver-id="<?= $driver_id ?>"
                     data-driver-name="<?= htmlspecialchars(
                         $driver_name_for_modal
                     ) ?>"
                 <?php endif; ?>
            >
                <div class="d-flex align-items-center justify-content-between">
                    <div class="driver-name h6 mb-0">
                        <span class="card-rank me-2">#<?= (int) $rank ?></span>
                        <?= htmlspecialchars($driver_name_display) ?>
                        <?php if (!empty($tierInfo["name"])): ?>
                            <span class="badge ms-2 <?= htmlspecialchars(
                                $tierInfo["class"] ?? ""
                            ) ?>">
                                <?= isset($tierInfo["icon"])
                                    ? $tierInfo["icon"] . " "
                                    : "" ?>
                                <?= htmlspecialchars($tierInfo["name"]) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="mt-2 <?= $click_classes ?>"
                 <?php if ($can_click): ?>
                     data-bs-toggle="modal"
                     data-bs-target="#detailsModal"
                     data-driver-id="<?= $driver_id ?>"
                     data-driver-name="<?= htmlspecialchars(
                         $driver_name_for_modal
                     ) ?>"
                 <?php endif; ?>
            >
                <div class="primary-metric <?= $avgPointsClass ?>">
                    <?= number_format(
                        (float) $score["media_punti"],
                        2,
                        ",",
                        "."
                    ) ?> pt
                </div>

                <div class="d-flex justify-content-between mt-2">
                    <div>
                        <strong><?= number_format(
                            (float) $score["media_incasso_orario"],
                            2,
                            ",",
                            "."
                        ) ?> €</strong>
                        <div class="text-muted"><?= htmlspecialchars(
                            $t["th_hourly_rate"] ?? "€/h medio"
                        ) ?></div>
                    </div>
                    <div>
                        <strong><?= number_format(
                            (float) $score["punti_totali"],
                            2,
                            ",",
                            "."
                        ) ?></strong>
                        <div class="text-muted"><?= htmlspecialchars(
                            $t["th_total_points"] ?? "P. Totali"
                        ) ?></div>
                    </div>
                    <div>
                        <strong><?= (int) $score["giorni_lavorati"] ?></strong>
                        <div class="text-muted"><?= htmlspecialchars(
                            $t["th_days_tracked"] ?? "Giorni"
                        ) ?></div>
                    </div>
                </div>
            </div>

            <?php
            $percMatt = isset($score["distribuzione_turni"]["mattina"])
                ? (int) $score["distribuzione_turni"]["mattina"]
                : 0;
            $percSera = isset($score["distribuzione_turni"]["sera"])
                ? (int) $score["distribuzione_turni"]["sera"]
                : 0;
            if ($percMatt + $percSera > 100) {
                $percSera = max(0, 100 - $percMatt);
            }
            ?>
            <div class="progress mt-3" style="height: 1.2rem;" title="<?= $percMatt ?>% Mattina / <?= $percSera ?>% Sera">
                <div class="progress-bar bg-warning text-dark" role="progressbar"
                     style="width: <?= $percMatt ?>%;" aria-valuenow="<?= $percMatt ?>" aria-valuemin="0" aria-valuemax="100">
                    ☀️ <?= $percMatt ?>%
                </div>
                <div class="progress-bar bg-primary" role="progressbar"
                     style="width: <?= $percSera ?>%;" aria-valuenow="<?= $percSera ?>" aria-valuemin="0" aria-valuemax="100">
                    🌙 <?= $percSera ?>%
                </div>
            </div>
        </div>
        <?php
        endforeach; ?>
    <?php endif; ?>
</div>
    </div>
</div>
<!-- === Capitolo: Goals settimanali (identico stile) === -->
<div class="card shadow-sm mt-4 explanation">
  <div class="card-body p-4">
    <h4 class="card-title"><?= htmlspecialchars($t["goals_expl_title"]) ?></h4>
    <hr>
    <dl class="row align-items-center">
      <dt class="col-sm-3"><?= htmlspecialchars($t["goals_p1_title"]) ?></dt>
      <dd class="col-sm-9"><?= $t["goals_p1_text"] ?></dd>

      <dt class="col-sm-3"><?= htmlspecialchars($t["goals_p2_title"]) ?></dt>
      <dd class="col-sm-9"><?= $t["goals_p2_text"] ?></dd>

      <dt class="col-sm-3"><?= htmlspecialchars($t["goals_p3_title"]) ?></dt>
      <dd class="col-sm-9"><?= $t["goals_p3_text"] ?></dd>

      <dt class="col-sm-3"><?= htmlspecialchars($t["goals_p4_title"]) ?></dt>
      <dd class="col-sm-9"><?= $t["goals_p4_text"] ?></dd>

      <dt class="col-sm-3"><?= htmlspecialchars($t["goals_p5_title"]) ?></dt>
      <dd class="col-sm-9"><?= $t["goals_p5_text"] ?></dd>
    </dl>
  </div>
</div>

<div class="card shadow-sm mt-5 explanation">
    <div class="card-body p-4">
        <h4 class="card-title"><?= htmlspecialchars(
            $t["explanation_title"]
        ) ?></h4><hr>
        <dl class="row align-items-center">
            <dt class="col-sm-3"><?= htmlspecialchars(
                $t["exp_p1_title"]
            ) ?></dt><dd class="col-sm-9"><?= $t["exp_p1_text"] ?></dd>
            <dt class="col-sm-3"><?= htmlspecialchars(
                $t["exp_p2_title"]
            ) ?></dt><dd class="col-sm-9"><?= $t["exp_p2_text"] ?></dd>
            <dt class="col-sm-3"><?= htmlspecialchars(
                $t["exp_p3_title"]
            ) ?></dt><dd class="col-sm-9"><?= $t["exp_p3_text"] ?></dd>
            <dt class="col-sm-3"><?= htmlspecialchars(
                $t["exp_p4_title"]
            ) ?></dt><dd class="col-sm-9"><?= $t["exp_p4_text"] ?></dd>
            <dt class="col-sm-3"><?= htmlspecialchars(
                $t["exp_p5_title"]
            ) ?></dt><dd class="col-sm-9"><?= $t["exp_p5_text"] ?></dd>
        </dl><hr>
        <div>
            <span class="badge <?= $apply_bonus == "yes"
                ? "bg-success"
                : "bg-secondary" ?> me-2"><?= htmlspecialchars(
     $t["bonus_status_active"]
 ) ?></span>
            <span class="badge <?= $apply_overtime == "yes"
                ? "bg-success"
                : "bg-secondary" ?>"><?= htmlspecialchars(
    $t["overtime_status_active"]
) ?></span>
        </div>
        <hr>
        <h5 class="mt-4">Vediamo 3 Esempi Pratici</h5>
        <p>Supponiamo una giornata con media incassi di <strong>150€</strong>. Il max incasso è 180€ e il min 120€. Entrambi i bonus sono attivi.</p>
        <div class="row">
            <div class="col-md-4 mb-3">
                <div class="card h-100">
                    <div class="card-body">
                        <h6 class="card-title">Autista A: L'Eccellente 🥇</h6>
                        <ul class="list-unstyled mb-0">
                            <li><strong>Incasso:</strong> 180€ (1° Classificato)</li>
                            <li><strong>Turno:</strong> 10.5 ore</li><hr class="my-2">
                            <li><strong>Punti Performance:</strong> +20 <em class="small text-muted">(+20% vs media)</em></li>
                            <li><strong>Bonus Posizione:</strong> +6 <em class="small text-muted">(10% di 60€)</em></li>
                            <li><strong>Punti Straordinari:</strong> +0.75 <em class="small text-muted">(1.5 ore extra * 0.5)</em></li><hr class="my-2">
                            <li class="mt-2"><strong>TOTALE GIORNO: <span class="points-positive fs-5">+26.75 Punti</span></strong></li>
                        </ul>
                    </div>
                </div>
            </div>
            <div class="col-md-4 mb-3">
                <div class="card h-100">
                    <div class="card-body">
                        <h6 class="card-title">Autista B: Il Costante 😐</h6>
                        <ul class="list-unstyled mb-0">
                            <li><strong>Incasso:</strong> 150€ (Metà classifica)</li>
                            <li><strong>Turno:</strong> 9 ore</li><hr class="my-2">
                            <li><strong>Punti Performance:</strong> 0 <em class="small text-muted">(in media)</em></li>
                            <li><strong>Bonus Posizione:</strong> 0</li>
                            <li><strong>Punti Straordinari:</strong> 0</li><hr class="my-2">
                            <li class="mt-2"><strong>TOTALE GIORNO: <span class="fs-5">0 Punti</span></strong></li>
                        </ul>
                    </div>
                </div>
            </div>
            <div class="col-md-4 mb-3">
                <div class="card h-100">
                    <div class="card-body">
                       <h6 class="card-title">Autista C: La Giornata No 👎</h6>
                        <ul class="list-unstyled mb-0">
                            <li><strong>Incasso:</strong> 120€ (Ultimo)</li>
                            <li><strong>Turno:</strong> 8 ore</li><hr class="my-2">
                            <li><strong>Punti Performance:</strong> -20 <em class="small text-muted">(-20% vs media)</em></li>
                            <li><strong>Bonus Posizione:</strong> -6 <em class="small text-muted">(penalità)</em></li>
                            <li><strong>Punti Ore Mancanti:</strong> -0.25 <em class="small text-muted">(1 ora in meno * 0.25)</em></li><hr class="my-2">
                            <li class="mt-2"><strong>TOTALE GIORNO: <span class="points-negative fs-5">-26.25 Punti</span></strong></li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
		<div class="card mt-3">
  <div class="card-header"><h5 class="mb-0">Confronti giusti: come evitiamo i “picchi falsi”</h5></div>
  <div class="card-body">
    <p>Per rendere il confronto più equo, il sistema:</p>
    <ul class="mb-3">
      <li><strong>Pulisce gli estremi</strong>: tagliamo i valori troppo bassi o troppo alti (statistica) così un giorno “pazzo” non rovina tutto.</li>
      <li><strong>Dà più peso a chi lavora di più</strong>: un turno più vicino alle 8/9 ore conta più di un turno di 2 ore.</li>
      <li><strong>Micro-turni fuori dalla media</strong>: le sessioni sotto le 2 ore non entrano nel calcolo della media del turno (ma il tuo punteggio rimane, solo più “morbido”).</li>
      <li><strong>Punti limitati al giorno</strong>: i punti giornalieri non possono schizzare troppo in alto o in basso (c’è un limite di sicurezza).</li>
    </ul>
    <p class="mb-0"><em>Esempio:</em> se qualcuno lavora solo due ore nel momento migliore, <strong>non abbassa i punti degli altri</strong>. La nostra media del turno lo considera poco e taglia gli estremi. Tu vieni confrontato con un riferimento pulito e proporzionato.</p>
  </div>
</div>	
	</div>
</div>

<!-- === Capitolo: Manuale PDF (identico stile) === -->
<div class="card shadow-sm mt-4 explanation">
  <div class="card-body p-4">
    <h4 class="card-title"><?= htmlspecialchars(
        $t["manual_block_title"]
    ) ?></h4>
    <hr>
    <p><?= $t["manual_block_text"] ?></p>
    <a href="manuale.pdf" target="_blank" rel="noopener"
       class="btn btn-primary">
       📄 <?= htmlspecialchars($t["manual_block_btn"]) ?>
    </a>
  </div>
</div>
</div> <div class="modal fade" id="detailsModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="detailsModalLabel">Dettaglio Performance</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <p>Andamento giornaliero per: <strong id="modalDriverName"></strong></p>
                <div class="mb-4" style="height: 250px;"><canvas id="performanceChart"></canvas></div>
				
				<hr class="my-4">
    <h5 class="mb-3">📈 Trend della Performance (ultimo mese)</h5>
    <div class="mb-3" style="height: 250px;">
        <canvas id="historicalTrendChart"></canvas>
    </div>
				
                <div class="table-responsive">
                    <table class="table table-sm table-bordered">
                        <thead class="table-light"><tr>
							<th><?= htmlspecialchars($t["modal_th_day"]) ?></th>
							<th><?= htmlspecialchars(
           $t["modal_th_hourly_rate"]
       ) ?></th><th><?= htmlspecialchars(
    $t["modal_th_day_avg"]
) ?></th><th><?= htmlspecialchars(
    $t["modal_th_position"]
) ?></th><th><?= htmlspecialchars(
    $t["modal_th_points_earned"]
) ?></th></tr></thead>
                        <tbody id="modalTbody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="notesModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Note per <span id="notesModalDriverName"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div id="notesHistory" class="mb-3" style="max-height: 300px; overflow-y: auto;"></div>
                <hr>
                <div>
                    <h5>Aggiungi Nuova Nota</h5>
                    <textarea id="newNoteText" class="form-control" rows="3" placeholder="Scrivi qui la tua nota..."></textarea>
                    <input type="hidden" id="noteDriverId">
                    <button id="saveNoteBtn" class="btn btn-primary mt-2">Salva Nota</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Inizializza tutti i tooltip di Bootstrap
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl)
    })

    const dailyDetails = <?= json_encode($processedDailyResults) ?>;
    const currentUser = <?= $user_session_data ?>;
    const localeCode = 'it-IT';
    const detailsModalEl = document.getElementById('detailsModal');
    const notesModalEl = document.getElementById('notesModal');
    let performanceChart = null;
	let historicalTrendChart = null; // <-- AGGIUNGI QUESTA RIGA
	
    detailsModalEl.addEventListener('show.bs.modal', function (event) {
        const row = event.relatedTarget;
        if (!row || !row.getAttribute('data-driver-name')) return;
        const driverName = row.getAttribute('data-driver-name');
        
        // Cerca il nome da visualizzare nella mappa
        const displayName = <?php echo json_encode(
            $autisti_nome_map
        ); ?>[driverName] || driverName;
        detailsModalEl.querySelector('#modalDriverName').textContent = displayName;
        
        const modalTbody = detailsModalEl.querySelector('#modalTbody');
        modalTbody.innerHTML = '';
        const driverData = dailyDetails[driverName];
        if (driverData) {
            driverData.sort((a, b) => new Date(a.giorno).getTime() - new Date(b.giorno).getTime());
            const labels = []; const pointsData = []; const backgroundColors = [];
            driverData.forEach(day => {
                const pointsClass = day.punti >= 0 ? 'points-positive' : 'points-negative';
                const shiftIcon = day.turno === 'Sera' ? '🌙' : '☀️';
                const tr = document.createElement('tr');
                tr.innerHTML = `<td>${new Date(day.giorno).toLocaleDateString(localeCode, {day: '2-digit', month: 'short'})} ${shiftIcon}</td><td><strong>€${day.incasso_orario.toFixed(2).replace('.', ',')}</strong></td><td>€${day.media_giorno.toFixed(2).replace('.', ',')}</td><td>${day.posizione}</td><td class="${pointsClass}">${day.punti.toFixed(2).replace('.', ',')}</td>`;
                modalTbody.appendChild(tr);
                labels.push(`${new Date(day.giorno).toLocaleDateString(localeCode, {day: '2-digit', month: 'short'})} ${shiftIcon}`);
                pointsData.push(day.punti.toFixed(2));
                backgroundColors.push(day.punti >= 0 ? 'rgba(25, 135, 84, 0.2)' : 'rgba(220, 53, 69, 0.2)');
            });
            const ctx = document.getElementById('performanceChart').getContext('2d');
            if (performanceChart) { performanceChart.destroy(); }
            performanceChart = new Chart(ctx, { type: 'line', data: { labels: labels, datasets: [{ label: 'Punti Giornalieri', data: pointsData, borderColor: 'rgba(13, 110, 253, 1)', backgroundColor: backgroundColors, fill: true, tension: 0.1, pointRadius: 5, pointHoverRadius: 7, pointBackgroundColor: (context) => { const value = context.raw; return value >= 0 ? 'rgba(25, 135, 84, 1)' : 'rgba(220, 53, 69, 1)'; } }] }, options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: false, title: { display: true, text: 'Punti' } } }, plugins: { legend: { display: false }, tooltip: { callbacks: { label: function(context) { return `Punti: ${context.raw}`; } } } } } });
        }
		
    // ▼▼▼ INSERISCI IL NUOVO BLOCCO DI CODICE ESATTAMENTE QUI ▼▼▼

// Cerca l'ID dell'autista dalla mappa per passarlo allo script
    const driverId = <?= json_encode($autisti_id_map) ?>[driverName];

    // Distrugge il grafico precedente per evitare sovrapposizioni
    if (historicalTrendChart) {
        historicalTrendChart.destroy();
    }

    // Se abbiamo trovato un ID autista, carica i dati del trend
    if (driverId) {
        // LEGGIAMO I VALORI DEI FILTRI DALLA PAGINA
        const bonusSelect = document.getElementById('apply_bonus');
        const overtimeSelect = document.getElementById('apply_overtime');

        // Per gli autisti, i filtri non esistono, quindi i bonus sono sempre 'no'
        const applyBonus = bonusSelect ? bonusSelect.value : 'no';
        const applyOvertime = overtimeSelect ? overtimeSelect.value : 'no';

        // AGGIUNGIAMO I FILTRI ALL'URL DELLA CHIAMATA
        fetch(`ajax_trend_data.php?driver_id=${driverId}&apply_bonus=${applyBonus}&apply_overtime=${applyOvertime}`)
            .then(response => response.json())
            .then(result => {
                if (result.success && result.data.length > 0) {
                    const ctxTrend = document.getElementById('historicalTrendChart').getContext('2d');
                    historicalTrendChart = new Chart(ctxTrend, {
                        type: 'line',
                        data: {
                            labels: result.labels,
                            datasets: [{
                                label: 'Media Punti', // Etichetta aggiornata
                                data: result.data,
                                borderColor: 'rgba(253, 126, 20, 1)',
                                backgroundColor: 'rgba(253, 126, 20, 0.1)',
                                fill: true,
                                tension: 0.3,
                                pointRadius: 3,
                                pointHoverRadius: 6
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            scales: {
                                y: { title: { display: true, text: 'Media PUNTI a quel giorno' } } // Etichetta aggiornata
                            },
                            plugins: { legend: { display: false } }
                        }
                    });
                } else {
                    // Se non ci sono dati, puliamo il canvas
                    const ctxTrend = document.getElementById('historicalTrendChart').getContext('2d');
                    ctxTrend.clearRect(0, 0, ctxTrend.canvas.width, ctxTrend.canvas.height);
                }
            })
            .catch(error => console.error('Errore nel caricamento del trend:', error));
   
    }

    // ▲▲▲ FINE DEL BLOCCO DA INSERIRE ▲▲▲
    });
    notesModalEl.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        const driverId = button.getAttribute('data-driver-id');
        const driverName = button.getAttribute('data-driver-name');
        notesModalEl.querySelector('#notesModalDriverName').textContent = driverName;
        notesModalEl.querySelector('#noteDriverId').value = driverId;
        notesModalEl.querySelector('#newNoteText').value = '';
        loadNotes(driverId);
    });
    function loadNotes(driverId) {
        const notesHistoryDiv = notesModalEl.querySelector('#notesHistory');
        notesHistoryDiv.innerHTML = '<p class="text-center">Caricamento note...</p>';
        fetch(`ajax_notes.php?get_notes_for=${driverId}`)
            .then(response => response.json())
            .then(data => {
                notesHistoryDiv.innerHTML = '';
                if (data.success && data.notes.length > 0) {
                    data.notes.forEach(note => {
                        const canEdit = (currentUser.id == note.author_id) || (currentUser.role === 'Amministratore');
                        const actionsHtml = canEdit ? `<div class="note-actions float-end"><a href="#" class="edit-note me-2" data-note-id="${note.id}">Modifica</a><a href="#" class="delete-note text-danger" data-note-id="${note.id}">Elimina</a></div>` : '';
                        const noteEl = document.createElement('div');
                        noteEl.classList.add('note-history-item');
                        noteEl.setAttribute('data-note-id', note.id);
                        noteEl.innerHTML = `<div>${actionsHtml}<p class="mb-1 note-text">${note.testo}</p></div><p class="note-meta mb-0"><strong>${note.autore}</strong> - ${note.data}</p>`;
                        notesHistoryDiv.appendChild(noteEl);
                    });
                } else {
                    notesHistoryDiv.innerHTML = '<p class="text-center text-muted">Nessuna nota presente per questo autista.</p>';
                }
            });
    }
    document.getElementById('saveNoteBtn').addEventListener('click', function() {
        const driverId = document.getElementById('noteDriverId').value;
        const noteText = document.getElementById('newNoteText').value;
        if (!noteText.trim()) { alert('Il testo della nota non può essere vuoto.'); return; }
        this.disabled = true;
        fetch('ajax_notes.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'save', driver_id: driverId, note_text: noteText }) })
            .then(response => response.json()).then(data => { if (data.success) { loadNotes(driverId); document.getElementById('newNoteText').value = ''; } else { alert('Errore nel salvataggio della nota.'); } }).finally(() => { this.disabled = false; });
    });
    notesModalEl.querySelector('#notesHistory').addEventListener('click', function(e) {
        e.preventDefault();
        const target = e.target;
        const noteId = target.getAttribute('data-note-id');
        const noteItem = target.closest('.note-history-item');
        if (target.classList.contains('delete-note')) {
            if (confirm('Sei sicuro di voler cancellare questa nota? L\'azione è irreversibile.')) {
                fetch('ajax_notes.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'delete', note_id: noteId }) })
                    .then(response => response.json()).then(data => { if(data.success) { noteItem.remove(); } else { alert('Errore: ' + data.message); } });
            }
        }
        if (target.classList.contains('edit-note')) {
            const noteTextP = noteItem.querySelector('.note-text');
            const originalText = noteTextP.innerHTML;
            noteItem.querySelector('div').innerHTML = `<textarea class="form-control form-control-sm mb-2" style="height: 80px;">${originalText}</textarea><button class="btn btn-sm btn-success save-edit-note" data-note-id="${noteId}">Salva</button><button class="btn btn-sm btn-secondary cancel-edit-note">Annulla</button>`;
            noteItem.querySelector('.cancel-edit-note').addEventListener('click', () => loadNotes(document.getElementById('noteDriverId').value));
            noteItem.querySelector('.save-edit-note').addEventListener('click', function() {
                const newText = noteItem.querySelector('textarea').value;
                fetch('ajax_notes.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'update', note_id: noteId, note_text: newText }) })
                    .then(response => response.json()).then(data => { if(data.success) { loadNotes(document.getElementById('noteDriverId').value); } else { alert('Errore: ' + data.message); } });
            });
        }
    });
	    // === AUTO-SCROLL ALLA MIA POSIZIONE (SOLO AUTISTA) ======================
    try {
        if (currentUser && currentUser.role === 'Autista') {

            function elVisible(el) {
                if (!el) return false;
                const r = el.getBoundingClientRect();
                return r.height > 0 && r.width > 0;
            }

            function scrollToMyRank() {
                // preferisci la riga desktop; se non c'è o è nascosta, usa la card mobile
                let el = document.getElementById('my-rank-desktop');
                if (!el || !elVisible(el)) el = document.getElementById('my-rank-mobile');
                if (!el) return;
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                // piccolo highlight temporaneo (se hai lo stile, altrimenti ignora)
                el.classList && el.classList.add('pulse');
                setTimeout(() => { el.classList && el.classList.remove('pulse'); }, 1400);
            }

            // A) al primo caricamento (leggero delay per dare tempo al DOM di montare)
            setTimeout(scrollToMyRank, 250);

            // B) su ogni submit di form (incluso quello con i 3 bottoni periodo)
            //    aggiungo un anchor all'action così dopo il reload il browser atterra già lì
            document.querySelectorAll('form').forEach(f => {
                f.addEventListener('submit', () => {
                    try {
                        let a = f.getAttribute('action') || window.location.pathname;
                        a = a.split('#')[0]; // rimuovo eventuale hash precedente
                        f.setAttribute('action', a + '#my-rank-desktop');
                    } catch(e) {}
                });
            });

            // C) se arrivo già con hash da un submit precedente, rifaccio lo scroll
            if (location.hash && (location.hash === '#my-rank-desktop' || location.hash === '#my-rank-mobile')) {
                setTimeout(scrollToMyRank, 150);
            }
        }
    } catch(e) {
        // silenzioso: non bloccare la pagina per eventuali piccole anomalie
        console.warn('Auto-scroll my rank skipped:', e);
    }
});
</script>
<style>
  #my-rank-desktop, #my-rank-mobile { box-shadow: 0 0 0 3px rgba(13,110,253,.22) inset; }
  #my-rank-desktop.pulse, #my-rank-mobile.pulse { animation: ugwPulse 1.2s ease-out 1; }
  @keyframes ugwPulse {
    0% { box-shadow:0 0 0 0 rgba(13,110,253,.45) inset }
    100%{ box-shadow:0 0 0 3px rgba(13,110,253,.22) inset }
  }
</style>
</body>
</html>