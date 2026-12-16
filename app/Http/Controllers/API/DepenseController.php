<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class DepenseController extends Controller
{
    use FinanceScope;

    public function index(Request $request)
    {
        return $this->entries($request, true);
    }

    public function show(Request $request, $id)
    {
        return ['data' => $this->scoped($request, true)->with('maintenance')->findOrFail($id)];
    }

    public function store(Request $request)
    {
        return $this->record($request, true);
    }

    public function annuler(Request $request, $id)
    {
        return $this->cancel($request, $id, true);
    }
}
