<?php

namespace App\Services\Shipping;

/**
 * Sumber tarif ongkir (D-020). Biteship menjadi implementasi berikutnya; pemanggil tidak perlu berubah.
 */
interface ShippingProvider
{
    /**
     * @param  array<string, string>  $address  Alamat pelanggan yang sudah divalidasi.
     * @param  bool  $toWarehouse  Barang retur: dari alamat pelanggan ke gudang (D-239), bukan sebaliknya.
     * @return list<array{courier: string, service: string, label: string, courier_name?: string, service_name?: string, fee: int, etd?: string, etd_unit?: string}>
     */
    public function rates(array $address, int $weightGram, bool $toWarehouse = false): array;
}
