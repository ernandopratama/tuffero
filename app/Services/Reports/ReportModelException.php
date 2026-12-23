<?php

namespace App\Services\Reports;

use RuntimeException;

/** Pesannya aman ditampilkan ke staf: hanya jenis kegagalan, tanpa isi permintaan atau jawaban. */
class ReportModelException extends RuntimeException {}
