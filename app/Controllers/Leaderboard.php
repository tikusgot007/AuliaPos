<?php

namespace App\Controllers;

use App\Services\LeaderboardService;

class Leaderboard extends BaseController
{
    public function index()
    {
        $initialData = (new LeaderboardService())->ambilDataLeaderboard();

        return view('layout/main', [
            'title'       => 'Leaderboard Karyawan | AULIA',
            'content'     => 'leaderboard/index',
            'initialData' => $initialData,
        ]);
    }

    public function data()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $data = (new LeaderboardService())->ambilDataLeaderboard();

        return $this->response->setJSON([
            'status' => 'success',
            'data'   => $data,
        ]);
    }
}
