<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    private const NAME='pq_attempts_mission_window';
    private const COLUMNS=['user_id','state','completed_at'];

    public function up(): void {
        // Idempotent across a successful DDL followed by interrupted ledger
        // persistence. Do not drop existing indexes or rewrite player data.
        foreach(Schema::getIndexes('attempts') as $index){
            if(strtolower($index['name'])===self::NAME&&$index['columns']!==self::COLUMNS)
                throw new RuntimeException('Unexpected existing mission index definition');
        }
        foreach(Schema::getIndexes('attempts') as $index){
            if(array_slice($index['columns'],0,count(self::COLUMNS))===self::COLUMNS)return;
        }
        $driver=DB::connection()->getDriverName();
        if(in_array($driver,['mysql','mariadb'],true)){
            // Fail safely rather than silently falling back to a table-copy or
            // long metadata-lock wait on shared hosting. The signed updater
            // already creates the verified backup and protects uncertain DDL.
            $old=(int)DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS pq_wait')->pq_wait;
            DB::statement('SET SESSION lock_wait_timeout = 10');
            try{
                DB::statement('ALTER TABLE attempts ADD INDEX pq_attempts_mission_window (user_id,state,completed_at), ALGORITHM=INPLACE, LOCK=NONE');
            }finally{DB::statement('SET SESSION lock_wait_timeout = '.max(1,$old));}
        }elseif($driver==='sqlite'){
            Schema::table('attempts',fn(Blueprint $t)=>$t->index(self::COLUMNS,self::NAME));
        }else{
            throw new RuntimeException('Unsupported database for mission window index');
        }
        if(!Schema::hasIndex('attempts',self::NAME))throw new RuntimeException('Mission index verification failed');
    }

    public function down(): void {
        throw new RuntimeException('Mission index is forward-only; use the verified recovery procedure.');
    }
};
