<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function index()
    {
        $customers = Customer::paginate(8);

        return view('Customer.Index', compact('customers'));
    }

    public function create()
    {
        return view('Customer.Create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'id_customer' => 'required|string|max:10|unique:customer,id_customer',
            'nama_customer' => 'required|string|max:100',
            'kontak' => 'nullable|string|max:50',
        ]);

        Customer::create($request->all());

        return redirect()->route('customer.index')->with('success', 'Customer berhasil ditambahkan.');
    }

    public function show(Customer $customer)
    {
        return view('Customer.Show', compact('customer'));
    }

    public function edit(Customer $customer)
    {
        return view('Customer.Edit', compact('customer'));
    }

    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'nama_customer' => 'required|string|max:100',
            'kontak' => 'nullable|string|max:50',
        ]);

        $customer->update($validated);

        return redirect()->route('customer.index')->with('success', 'Customer berhasil diperbarui.');
    }

    public function destroy(Customer $customer)
    {
        $hasHistory = DB::transaction(function () use ($customer) {
            $customer = Customer::whereKey($customer->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($customer->nota()->withTrashed()->exists()) {
                return true;
            }

            $customer->delete();

            return false;
        });

        if ($hasHistory) {
            return back()->with('error', 'Customer tidak dapat dihapus karena masih memiliki riwayat nota penjualan.');
        }

        return redirect()->route('customer.index')->with('success', 'Customer berhasil dihapus.');
    }
}
