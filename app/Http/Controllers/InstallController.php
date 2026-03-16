<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use DB;
use Hash;
use App\Models\BusinessSetting;
use App\Models\User;
use MehediIitdu\CoreComponentRepository\CoreComponentRepository;
use Session;
use ZipArchive;

class InstallController extends Controller
{
    public function step0() {
        return view('installation.step0');
    }

    public function step1() {
        $permission['curl_enabled']           = function_exists('curl_version');
        $permission['db_file_write_perm']     = is_writable(base_path('.env'));
        $permission['routes_file_write_perm'] = is_writable(base_path('app/Providers/RouteServiceProvider.php'));
        return view('installation.step1', compact('permission'));
    }

    public function step2() {
        return view('installation.step2');
    }

    public function step3($error = "") {
        CoreComponentRepository::instantiateShopRepository();
        if($error == ""){
            return view('installation.step3');
        }else {
            return view('installation.step3', compact('error'));
        }
    }

    public function step4() {
        return view('installation.step4');
    }

    public function step5() {
        return view('installation.step5');
    }

    public function purchase_code(Request $request) {
        if (\App\Utility\CategoryUtility::create_initial_category($request->purchase_code) == false) {
            flash("Sorry! The purchase code you have provided is not valid.")->error();
            return back();
        }
        if ($request->system_key == null) {
            flash("Sorry! The System Key required")->error();
            return back();
        }
        Session::put('purchase_code', $request->purchase_code);
        $this->writeEnvironmentFile('SYSTEM_KEY', $request->system_key);
        return redirect('step3');
    }

    public function system_settings(Request $request) {
        $businessSetting = BusinessSetting::where('type', 'system_default_currency')->first();
        $businessSetting->value = $request->system_default_currency;
        $businessSetting->save();

        $businessSetting = BusinessSetting::where('type', 'home_default_currency')->first();
        $businessSetting->value = $request->system_default_currency;
        $businessSetting->save();

        // Allow installer to be re-submitted without crashing on duplicate email.
        $user = User::where('email', $request->admin_email)->first();
        if (!$user) {
            $user = new User;
            $user->email = $request->admin_email;
            $user->email_verified_at = now();
        }

        $user->name      = $request->admin_name;
        $user->password  = Hash::make($request->admin_password);
        $user->user_type = 'admin';
        $user->save();

        //Assign Super-Admin Role
        $user->assignRole(['Super Admin']);

        if (Session::has('purchase_code')) {
            $business_settings = new BusinessSetting;
            $business_settings->type = 'purchase_code';
            $business_settings->value = Session::get('purchase_code');
            $business_settings->save();
            Session::forget('purchase_code');
        }
        return view('installation.step6');
    }
    public function database_installation(Request $request) {

        if(self::check_database_connection($request->DB_HOST, $request->DB_DATABASE, $request->DB_USERNAME, $request->DB_PASSWORD)) {
            $path = base_path('.env');
            if (file_exists($path)) {
                foreach ($request->types as $type) {
                    $this->writeEnvironmentFile($type, $request[$type]);
                }
                return redirect('step4');
            }else {
                return redirect('step3');
            }
        }else {
            return redirect('step3/database_error');
        }
    }

    public function import_sql() {
        $this->resetDatabaseForFreshImport();
        $sql_path = base_path('shop.sql');
        $this->importSqlFile($sql_path);
        return redirect('step5');
    }

    public function import_sql_with_demo() {
        $this->resetDatabaseForFreshImport();
        $sql_path = base_path('shop.sql');
        $this->importSqlFile($sql_path);

        // import sql
        $sql_path = base_path('public/demo.sql');
        $this->importSqlFile($sql_path);

        // extract images
        $zip = new ZipArchive;
        $zip->open(base_path('public/uploads.zip'));
        $zip->extractTo('public/uploads/all/');
        flash(translate('Demo data uploaded successfully'))->success();
        return redirect('step5');
    }

    function check_database_connection($db_host = "", $db_name = "", $db_user = "", $db_pass = "") {

        if(@mysqli_connect($db_host, $db_user, $db_pass, $db_name)) {
            return true;
        }else {
            return false;
        }
    }

    private function importSqlFile($sqlPath)
    {
        $handle = fopen($sqlPath, 'r');

        if ($handle === false) {
            throw new \RuntimeException('Unable to read SQL file: '.$sqlPath);
        }

        $statement = '';

        while (($line = fgets($handle)) !== false) {
            $trimmedLine = trim($line);

            if ($trimmedLine === '' || str_starts_with($trimmedLine, '--') || str_starts_with($trimmedLine, '/*') || str_starts_with($trimmedLine, '*/')) {
                continue;
            }

            $statement .= $line;

            if (str_ends_with(rtrim($trimmedLine), ';')) {
                $this->executeSqlStatement($statement);
                $statement = '';
            }
        }

        if (trim($statement) !== '') {
            $this->executeSqlStatement($statement);
        }

        fclose($handle);
    }

    private function resetDatabaseForFreshImport()
    {
        $databaseName = DB::getDatabaseName();
        $tables = DB::select('SHOW TABLES');
        $tableKey = 'Tables_in_'.$databaseName;

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            foreach ($tables as $table) {
                $row = (array) $table;
                $tableName = $row[$tableKey] ?? reset($row);

                if (!empty($tableName)) {
                    $escapedTable = str_replace('`', '``', $tableName);
                    DB::statement("DROP TABLE IF EXISTS `{$escapedTable}`");
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function executeSqlStatement($statement)
    {
        $statement = trim($statement);

        if ($statement === '') {
            return;
        }

        $maxChunkSize = 1024 * 1024; // Keep each SQL packet around 1MB.

        if (strlen($statement) > $maxChunkSize && preg_match('/^INSERT\s+INTO\s+/i', $statement)) {
            $this->executeLargeInsertInChunks($statement, $maxChunkSize);
            return;
        }

        DB::unprepared($statement);
    }

    private function executeLargeInsertInChunks($statement, $maxChunkSize)
    {
        $statement = rtrim($statement, "; \t\n\r\0\x0B");
        $matches = [];

        if (!preg_match('/^(INSERT\s+INTO\s+.+?\s+VALUES\s*)(.+)$/is', $statement, $matches)) {
            DB::unprepared($statement.';');
            return;
        }

        $prefix = $matches[1];
        $valuesPart = $matches[2];
        $tuples = $this->splitInsertValueTuples($valuesPart);

        if (empty($tuples)) {
            DB::unprepared($statement.';');
            return;
        }

        $currentTuples = [];
        $currentLength = strlen($prefix) + 1;

        foreach ($tuples as $tuple) {
            $tupleLength = strlen($tuple);
            $separatorLength = empty($currentTuples) ? 0 : 1;

            if (!empty($currentTuples) && ($currentLength + $separatorLength + $tupleLength + 1) > $maxChunkSize) {
                DB::unprepared($prefix.implode(',', $currentTuples).';');
                $currentTuples = [];
                $currentLength = strlen($prefix) + 1;
            }

            $currentTuples[] = $tuple;
            $currentLength += $separatorLength + $tupleLength;
        }

        if (!empty($currentTuples)) {
            DB::unprepared($prefix.implode(',', $currentTuples).';');
        }
    }

    private function splitInsertValueTuples($valuesPart)
    {
        $tuples = [];
        $buffer = '';
        $inString = false;
        $stringDelimiter = '';
        $escapeNext = false;
        $depth = 0;
        $length = strlen($valuesPart);

        for ($i = 0; $i < $length; $i++) {
            $char = $valuesPart[$i];

            if ($escapeNext) {
                $buffer .= $char;
                $escapeNext = false;
                continue;
            }

            if ($char === '\\') {
                $buffer .= $char;
                if ($inString) {
                    $escapeNext = true;
                }
                continue;
            }

            if ($inString) {
                $buffer .= $char;
                if ($char === $stringDelimiter) {
                    $inString = false;
                    $stringDelimiter = '';
                }
                continue;
            }

            if ($char === '"' || $char === "'") {
                $inString = true;
                $stringDelimiter = $char;
                $buffer .= $char;
                continue;
            }

            if ($char === '(') {
                $depth++;
                $buffer .= $char;
                continue;
            }

            if ($char === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                $buffer .= $char;

                if ($depth === 0) {
                    $tuple = trim($buffer);
                    if ($tuple !== '') {
                        $tuples[] = $tuple;
                    }
                    $buffer = '';

                    // Skip commas and whitespace between tuples.
                    while (($i + 1) < $length && ($valuesPart[$i + 1] === ',' || ctype_space($valuesPart[$i + 1]))) {
                        $i++;
                    }
                }
                continue;
            }

            $buffer .= $char;
        }

        $remaining = trim($buffer);
        if ($remaining !== '') {
            $tuples[] = $remaining;
        }

        return $tuples;
    }

    public function writeEnvironmentFile($type, $val) {
        $path = base_path('.env');
        if (file_exists($path)) {
            $val = '"'.trim($val).'"';
            if(is_numeric(strpos(file_get_contents($path), $type)) && strpos(file_get_contents($path), $type) >= 0){
                file_put_contents($path, str_replace(
                    $type.'="'.env($type).'"', $type.'='.$val, file_get_contents($path)
                ));
            }
            else{
                file_put_contents($path, file_get_contents($path)."\r\n".$type.'='.$val);
            }
        }
    }
}
