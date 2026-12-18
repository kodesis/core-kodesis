<?php

defined('BASEPATH') or exit('No direct script access allowed');

class M_outgoing extends CI_Model
{
	public function __construct()
	{
		parent::__construct();
		$this->load->database();
	}

	private $table = 'out_csd';

	private $orderable = [
		0  => 'o.csd_num',
		1  => 'o.no_csd',
		2  => 'o.smu',
		3  => 'o.no_pesawat',
		4  => 'o.tanggal_terbang',
		5  => 'o.komoditi',
		6  => 'o.koli_smu',
		7  => 'o.berat_smu',
		8  => 'o.tgl_csd',
		9  => 'o.jaster',
		// 8  => 'o.metode_pemeriksaan',
		// 9 => 'o.debit',
		// 10 => 'o.kredit',
		// 11 => 'o.is_delivery',  // tambah
		// 12 => 'o.status',       // geser
	];

	private function _base_query()
	{
		$this->cb->select("
        o.*
    ", FALSE)
			->from('out_csd o');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('o.csd_num', $search)
				->or_like('o.no_csd', $search)
				->or_like('o.smu', $search)
				->or_like('o.no_pesawat', $search)
				->or_like('o.tanggal_terbang', $search)
				->or_like('o.komoditi', $search)
				->or_like('o.tgl_csd', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable[$orderCol])) {
			$col = $this->orderable[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('o.csd_num', 'DESC');
		}
	}

	public function get_datatables()
	{
		$this->_base_query();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered()
	{
		$this->_base_query();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table);
	}

	public function insert_kemasan_smu($data)
	{
		return $this->cb->insert('out_list', $data);
	}

	public function update_kemasan_smu($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_list', $data);
	}

	public function get_kemasan_smu_by_uid($uid)
	{
		return $this->cb->where('uid', $uid)->get('out_list')->row();
	}

	public function insert_csd($data)
	{
		return $this->cb->insert('out_csd', $data);
	}

	public function update_csd($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_csd', $data);
	}

	private $table_csd_actual = 'ra_csd';

	private $orderable_csd_actual = [
		0  => 'c.csd_num',
		1  => 'c.no_csd',
		2  => 'o.smu',
		3  => 'o.komoditi',
		4  => 'c.status_keamanan',
		5  => 'c.methode_pemeriksaan',
		6  => 'c.status',
		7  => 'c.tgl_csd',
		8  => 'nama_avsec',
		9  => 'o.jaster',
	];

	// =========================================================================
	// CSD ACTUAL (versi TANPA JOIN out_list <-> ra_csd)
	//
	// Dulu: out_list LEFT JOIN ra_csd ON c.smu_uid = o.uid + ORDER BY CASE ...
	// -> MySQL menggabungkan & mengurutkan SEMUA baris tiap request, dan bila
	// tipe smu_uid beda dengan out_list.uid join-nya tidak bisa pakai index.
	// Sekarang: ambil kolom kecil dari tiap tabel (1x per request), filter &
	// urutkan di PHP, lalu ambil data lengkap hanya untuk baris di halaman ini.
	// Hasil (isi, urutan, jumlah) sama dengan query lama.
	// =========================================================================

	private $csd_actual_cache = null;

	/** Samakan uid "12" / 12 / "012" seperti perbandingan angka di MySQL */
	private function _uid_key($v)
	{
		if ($v === null || $v === '') {
			return null;
		}
		$v = trim((string) $v);
		return is_numeric($v) ? (string) (0 + $v) : $v;
	}

	/** Perbandingan nilai untuk sorting (mirip ORDER BY MySQL, NULL paling kecil) */
	private function _csd_cmp($a, $b)
	{
		if ($a === $b) {
			return 0;
		}
		if ($a === null || $a === '') {
			return ($b === null || $b === '') ? 0 : -1;
		}
		if ($b === null || $b === '') {
			return 1;
		}
		if (is_numeric($a) && is_numeric($b)) {
			return (0 + $a) <=> (0 + $b);
		}
		return strcasecmp((string) $a, (string) $b);
	}

	/**
	 * Daftar pasangan [o_uid, c_uid] yang sudah difilter & diurutkan,
	 * dihitung sekali per request (dipakai get_datatables + 2 fungsi count).
	 */
	private function _csd_actual_pairs()
	{
		$search   = trim((string) ($_POST['search']['value'] ?? ''));
		$orderCol = $_POST['order'][0]['column'] ?? null;
		$orderDir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
		$sig      = md5(json_encode([$search, $orderCol, $orderDir]));

		if ($this->csd_actual_cache !== null && $this->csd_actual_cache['sig'] === $sig) {
			return $this->csd_actual_cache;
		}

		// 1) SMU yang sudah BTB (kolom kecil saja)
		$olist = $this->cb->select('uid, smu, komoditi, jaster, no_pesawat, tanggal_terbang')
			->where('btb_p', '1')
			->get('out_list')->result();

		// 2) Semua CSD (kolom kecil saja), dikelompokkan per SMU
		$csd_rows = $this->cb->select('uid, smu_uid, csd_num, no_csd, tgl_csd, status_keamanan, methode_pemeriksaan, status, avsec_uid')
			->order_by('uid', 'ASC')
			->get('ra_csd')->result();
		$csd_by_smu = [];
		foreach ($csd_rows as $c) {
			$k = $this->_uid_key($c->smu_uid);
			if ($k !== null) {
				$csd_by_smu[$k][] = $c;
			}
		}

		// 3) Nama avsec (tabel master kecil)
		$avsec = [];
		foreach ($this->cb->select('uid, nama')->get('out_avsec')->result() as $a) {
			$avsec[$this->_uid_key($a->uid)] = $a->nama;
		}

		// 4) Bentuk pasangan seperti LEFT JOIN
		$pairs = [];
		foreach ($olist as $o) {
			$list = $csd_by_smu[$this->_uid_key($o->uid)] ?? [null];
			foreach ($list as $c) {
				$pairs[] = [
					'o' => $o,
					'c' => $c,
					'nama_avsec' => ($c && $c->avsec_uid !== null) ? ($avsec[$this->_uid_key($c->avsec_uid)] ?? null) : null,
				];
			}
		}

		// 5) Pencarian (LIKE '%...%', tidak case-sensitive)
		if ($search !== '') {
			$has = function ($v) use ($search) {
				return $v !== null && $v !== '' && mb_stripos((string) $v, $search) !== false;
			};
			$pairs = array_values(array_filter($pairs, function ($p) use ($has) {
				$o = $p['o'];
				$c = $p['c'];
				return ($c && ($has($c->csd_num) || $has($c->no_csd) || $has($c->tgl_csd)))
					|| $has($o->smu) || $has($o->no_pesawat) || $has($o->tanggal_terbang) || $has($o->komoditi);
			}));
		}

		// 6) Urutan
		$field = ($orderCol !== null && !empty($this->orderable_csd_actual[$orderCol]))
			? $this->orderable_csd_actual[$orderCol] : null;

		if ($field !== null) {
			$get = function ($p) use ($field) {
				if ($field === 'nama_avsec') {
					return $p['nama_avsec'];
				}
				[$t, $col] = explode('.', $field, 2);
				$row = ($t === 'c') ? $p['c'] : $p['o'];
				return $row ? ($row->$col ?? null) : null;
			};
			$sign = $orderDir === 'ASC' ? 1 : -1;
			usort($pairs, function ($a, $b) use ($get, $sign) {
				$r = $this->_csd_cmp($get($a), $get($b)) * $sign;
				return $r !== 0 ? $r : ((int) $b['o']->uid <=> (int) $a['o']->uid);
			});
		} else {
			// Default: belum ada CSD di atas (SMU terbaru dulu), lalu yang sudah ada CSD (no_csd DESC)
			usort($pairs, function ($a, $b) {
				$ha = $a['c'] ? 1 : 0;
				$hb = $b['c'] ? 1 : 0;
				if ($ha !== $hb) {
					return $ha <=> $hb;
				}
				if (!$ha) {
					return (int) $b['o']->uid <=> (int) $a['o']->uid;
				}
				$r = $this->_csd_cmp($b['c']->no_csd, $a['c']->no_csd);
				return $r !== 0 ? $r : ((int) $b['c']->uid <=> (int) $a['c']->uid);
			});
		}

		// 7) recordsTotal = jumlah CSD yang SMU-nya ada di out_list (sama seperti query lama)
		$all_o = [];
		foreach ($this->cb->select('uid')->get('out_list')->result() as $r) {
			$all_o[$this->_uid_key($r->uid)] = true;
		}
		$total = 0;
		foreach ($csd_by_smu as $k => $list) {
			if (isset($all_o[$k])) {
				$total += count($list);
			}
		}

		$this->csd_actual_cache = ['sig' => $sig, 'pairs' => $pairs, 'total' => $total];
		return $this->csd_actual_cache;
	}

	// =========================================================================
	// DATATABLE GET DATA METHOD
	// =========================================================================
	public function get_datatables_csd_actual()
	{
		$pairs = $this->_csd_actual_pairs()['pairs'];

		if (isset($_POST['length']) && $_POST['length'] != -1) {
			$pairs = array_slice($pairs, max(0, intval($_POST['start'] ?? 0)), max(0, intval($_POST['length'])));
		}
		if (empty($pairs)) {
			return [];
		}

		// Data lengkap hanya untuk baris di halaman ini
		$c_uids = [];
		$o_uids = [];
		foreach ($pairs as $p) {
			$o_uids[] = $p['o']->uid;
			if ($p['c']) {
				$c_uids[] = $p['c']->uid;
			}
		}
		$c_full = [];
		if ($c_uids) {
			foreach ($this->cb->where_in('uid', array_values(array_unique($c_uids)))->get('ra_csd')->result_array() as $c) {
				$c_full[$c['uid']] = $c;
			}
		}
		$o_full = [];
		foreach ($this->cb->select('uid, smu, komoditi, jaster')->where_in('uid', array_values(array_unique($o_uids)))->get('out_list')->result() as $o) {
			$o_full[$o->uid] = $o;
		}
		$c_null = array_fill_keys($this->cb->list_fields('ra_csd'), null);

		// Susunan kolom meniru SELECT lama:
		// c.uid as csd_uid, c.*, o.uid as smu_uid_val, o.smu, o.komoditi, o.jaster, a.nama as nama_avsec
		$rows = [];
		foreach ($pairs as $p) {
			$c   = $p['c'] ? ($c_full[$p['c']->uid] ?? $c_null) : $c_null;
			$o   = $o_full[$p['o']->uid] ?? $p['o'];
			$row = ['csd_uid' => $p['c'] ? $p['c']->uid : null] + $c;
			$row['smu_uid_val'] = $o->uid;
			$row['smu']         = $o->smu;
			$row['komoditi']    = $o->komoditi;
			$row['jaster']      = $o->jaster;
			$row['nama_avsec']  = $p['nama_avsec'];
			$rows[] = (object) $row;
		}

		return $rows;
	}

	// =========================================================================
	// DATATABLE COUNT METHODS
	// =========================================================================
	public function count_filtered_csd_actual()
	{
		return count($this->_csd_actual_pairs()['pairs']);
	}

	public function count_all_csd_actual()
	{
		return $this->_csd_actual_pairs()['total'];
	}

	// ===============================
	// DAFTAR DO
	// ===============================

	private $table_reject = 'out_reject_item_list';

	private $orderable_reject = [
		0  => 'o.uid',
		1  => 'o.jam',
		2  => 'o.tanggal',
		3  => 'o.no_flight',
		4  => 'nama_pengirim',
		5  => 'nama_agen',
		6  => 'nama_avsec',
		7  => 'nama_tujuan',
		8  => 'o.smu',
		9  => 'o.isi_pti',
		// 8  => 'o.metode_pemeriksaan',
		// 9 => 'o.debit',
		// 10 => 'o.kredit',
		// 11 => 'o.is_delivery',  // tambah
		// 12 => 'o.status',       // geser
	];

	private function _base_query_reject()
	{
		$this->cb->select("
        o.*, p.nama as nama_pengirim, a.nama as nama_agen, t.nama as nama_tujuan, av.nama as nama_avsec
    ", FALSE)
			->from('out_reject_item_list o')
			->join('out_pengirim p',  'p.uid = o.uid_pengirim',  'left')
			->join('out_agent a',  'a.uid = o.uid_agen',  'left')
			->join('out_tujuan t',  't.kode_kota = o.tujuan',  'left')
			->join('out_avsec av',  'av.uid = o.avsec_uid',  'left');

		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('o.jam', $search)
				->or_like('o.tanggal', $search)

				->or_like('o.no_flight', $search)
				->or_like('nama_pengirim', $search)
				->or_like('nama_agen', $search)
				->or_like('o.avsec_nama', $search)
				->or_like('nama_tujuan', $search)
				->or_like('o.smu', $search)
				->or_like('o.isi_pti', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_reject[$orderCol])) {
			$col = $this->orderable_reject[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('o.csd_num', 'DESC');
		}
	}

	public function get_datatables_reject()
	{
		$this->_base_query_reject();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_reject()
	{
		$this->_base_query_reject();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_reject()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_reject);
	}

	public function insert_reject($data)
	{
		return $this->cb->insert('out_reject_item_list', $data);
	}

	public function update_reject($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_reject_item_list', $data);
	}

	// ===============================
	// DAFTAR DO
	// ===============================
	private $table_do = 'out_ch';

	private $orderable_do = [
		0  => 'o.no_do ',
		1  => 'o.no_ch',
		2  => 'o.wh_name',
		3  => 'o.total_koli',
		4  => 'o.total_berat',       // driver
		5  => 't.no_segel',  // truck
		6  => 'o.no_sticker',
		7  => 'o.truck_uid',
		8  => 'o.driver_uid',
		9  => 'o.tgl_ch',
		10 => 'u.nama',       // user_do
	];

	private function _base_query_do()
	{
		$this->cb->select("
        o.*,
        d.nama as nama_driver,
        t.no_polisi,
        u.nama as nama_user_do
    ", FALSE)
			->from('out_ch o')
			->join('out_driver d', 'd.uid = o.driver_uid', 'left')
			->join('out_truck t',  't.uid = o.truck_uid',  'left')
			->join($this->db->database . '.users u',      'u.nip = o.user',    'left');
		// ->where('o.is_do', '1');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('o.no_do', $search)
				->or_like('o.no_ch', $search)
				->or_like('o.wh_name', $search)
				->or_like('o.total_koli', $search)
				->or_like('o.total_berat', $search)
				->or_like('t.no_segel', $search)
				->or_like('o.no_sticker', $search)
				->or_like('o.tgl_ch', $search)
				->or_like('u.nama', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_do[$orderCol])) {
			$col = $this->orderable_do[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('o.csd_num', 'DESC');
		}
	}

	public function get_datatables_do()
	{
		$this->_base_query_do();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_do()
	{
		$this->_base_query_do();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_do()
	{
		return $this->cb->count_all_results($this->table_do);
	}

	private $table_kemasan_smu = 'out_list';

	private $orderable_kemasan_smu = [
		0  => 'o.uid',
		1  => 'o.catg_smu',
		2  => 'o.smu',
		3  => 'o.tujuan',
		4  => 'o.jumlah',
		5  => 'o.gross',
		6  => 'o.volume',
		7  => 'o.nama_pengirim',
		8  => 'o.post_date',
		9  => 'o.jaster',
		10 => 'o.btb_p',
	];

	private function _base_query_kemasan_smu()
	{
		$this->cb->select("
            o.*
        ", FALSE)
			->from('out_list o')
			->join($this->db->database . '.users u', 'u.nip = o.user_in', 'left');

		// Logic Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('o.smu', $search)
				->or_like('o.tujuan', $search)
				->or_like('o.jumlah', $search)
				->or_like('o.gross', $search)
				->or_like('o.volume', $search)
				->or_like('o.nama_pengirim', $search)
				->or_like('o.post_date', $search)
				->group_end();
		}

		// =========================================================================
		// LOGIKA SORTING PRIORITAS KUSTOM (Sesuai Permintaan)
		// =========================================================================
		$custom_priority_order = "CASE 
            -- Prioritas 5 (Paling bawah): Jika data merupakan SMU lama
            WHEN (o.smu_lama IS NOT NULL AND o.smu_lama != '0' AND o.smu_lama != '') THEN 5

            -- Prioritas 1 (Paling atas): Volume ada isinya (>0) dan belum di-BTB (btb_p != '1')
            WHEN (o.volume > 0 AND o.volume IS NOT NULL AND o.volume != '') AND (o.btb_p != '1' OR o.btb_p IS NULL) THEN 1

            -- Prioritas 2 (Kedua): Volume kosong, bernilai 0, atau NULL
            WHEN (o.volume = '0' OR o.volume = '' OR o.volume IS NULL) THEN 2
			
            -- Prioritas 3 (Ketiga): Volume ada isinya (>0) dan sudah di-BTB (btb_p = '1')
            WHEN (o.volume > 0 AND o.volume IS NOT NULL AND o.volume != '') AND o.btb_p = '1' THEN 3

            -- Prioritas 4 (Ketiga): Volume ada isinya (>0) dan sudah di-Invoice (out_p = '1')
            WHEN (o.volume > 0 AND o.volume IS NOT NULL AND o.volume != '') AND o.out_p = '1' THEN 4

            -- Cadangan fallback default
            ELSE 5
        END";

		// Terapkan sorting kustom terlebih dahulu (escape di-set ke FALSE agar query raw SQL CASE WHEN tidak rusak)


		// =========================================================================
		// URUTAN KEDUA (Sub-sorting berdasarkan pilihan kolom DataTables ATAU default post_date/uid)
		// =========================================================================
		$orderCol = $_POST['order'][0]['column'] ?? null;
		if ($orderCol !== null && !empty($this->orderable_kemasan_smu[$orderCol])) {
			$col = $this->orderable_kemasan_smu[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// Default sub-sorting menggunakan post_date terbaru dan uid terbaru
			// $this->cb->order_by('o.post_date', 'DESC');
			$this->cb->order_by($custom_priority_order, 'ASC', FALSE);
			$this->cb->order_by('o.uid', 'DESC');
			// $this->cb->order_by('o.uid', 'ASC');
		}
	}

	public function get_datatables_kemasan_smu()
	{
		$this->_base_query_kemasan_smu();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_kemasan_smu()
	{
		$this->_base_query_kemasan_smu();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_kemasan_smu()
	{
		return $this->cb->count_all_results($this->table_kemasan_smu);
	}

	// ====================================
	// OUT LIST BTB
	// ====================================

	private $table_btb = 'out_list_btb';

	private $orderable_btb = [
		0  => 'b.no',
		1  => 'o.smu',
		2  => 'o.nama_agent',
		3  => 'b.total_pieces',
		4  => 'b.total_gross',
		5  => 'b.total_volume',
		6  => 'o.jaster',
		7 => 'b.tanggal',
		8 => 'o.out_date',
		9  => 'u.nama',
		10  => 'o.out_p',
	];

	// =========================================================================
	// DAFTAR BTB (versi TANPA JOIN out_list_btb <-> out_list <-> users)
	//
	// Dulu: out_list_btb LEFT JOIN out_list ON o.btb_uid = b.uid
	//       LEFT JOIN <db>.users ON u.nip = b.user, ORDER BY o.out_p ...
	// -> btb_uid (teks) vs uid (angka) tidak bisa pakai index, sehingga MySQL
	// membaca seluruh out_list untuk SETIAP BTB, lalu mengurutkan semuanya.
	// Sekarang: ambil kolom kecil dari tiap tabel (1x per request), filter &
	// urutkan di PHP, lalu ambil data lengkap hanya untuk baris di halaman ini.
	// Hasil (isi, urutan, jumlah) sama dengan query lama.
	// =========================================================================

	private $btb_cache = null;

	/** Perbandingan nilai untuk sorting BTB: NULL < '' < nilai lain (seperti MySQL) */
	private function _btb_cmp($a, $b)
	{
		if ($a === $b) {
			return 0;
		}
		if ($a === null) {
			return -1;
		}
		if ($b === null) {
			return 1;
		}
		if ($a === '' || $b === '') {
			return $a === '' ? -1 : 1;
		}
		if (is_numeric($a) && is_numeric($b)) {
			return (0 + $a) <=> (0 + $b);
		}
		return strcasecmp((string) $a, (string) $b);
	}

	/**
	 * Pasangan [BTB, SMU] yang sudah difilter & diurutkan, dihitung sekali
	 * per request (dipakai get_datatables_btb + count_filtered_btb).
	 */
	private function _btb_pairs()
	{
		$search   = trim((string) ($_POST['search']['value'] ?? ''));
		$orderCol = $_POST['order'][0]['column'] ?? null;
		$orderDir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
		$sig      = md5(json_encode([$search, $orderCol, $orderDir]));

		if ($this->btb_cache !== null && $this->btb_cache['sig'] === $sig) {
			return $this->btb_cache['pairs'];
		}

		// 1) Semua BTB (kolom kecil saja)
		$btb = $this->cb->select('uid, no, total_pieces, total_gross, total_volume, tanggal, user')
			->get('out_list_btb')->result();

		// 2) SMU yang punya BTB (kolom kecil saja), dikelompokkan per BTB
		$smu_by_btb = [];
		$smu_rows = $this->cb->select('uid, btb_uid, smu, nama_agent, out_p, out_date, jaster')
			->where("btb_uid IS NOT NULL AND btb_uid <> ''", NULL, FALSE)
			->order_by('uid', 'ASC')
			->get('out_list')->result();
		foreach ($smu_rows as $o) {
			$k = $this->_uid_key($o->btb_uid);
			if ($k !== null) {
				$smu_by_btb[$k][] = $o;
			}
		}

		// 3) Nama user dari DB utama (hanya nip yang dipakai)
		$nips = [];
		foreach ($btb as $b) {
			if ($b->user !== null && $b->user !== '') {
				$nips[$b->user] = true;
			}
		}
		$user_nama = [];
		if ($nips) {
			foreach ($this->db->select('nip, nama')->where_in('nip', array_keys($nips))->get('users')->result() as $u) {
				$user_nama[strtolower(trim($u->nip))] = $u->nama;
			}
		}

		// 4) Pasangan seperti LEFT JOIN
		$pairs = [];
		foreach ($btb as $b) {
			$nama = ($b->user !== null) ? ($user_nama[strtolower(trim($b->user))] ?? null) : null;
			foreach ($smu_by_btb[$this->_uid_key($b->uid)] ?? [null] as $o) {
				$pairs[] = ['b' => $b, 'o' => $o, 'nama' => $nama];
			}
		}

		// 5) Pencarian (LIKE '%...%', tidak case-sensitive)
		if ($search !== '') {
			$has = function ($v) use ($search) {
				return $v !== null && $v !== '' && mb_stripos((string) $v, $search) !== false;
			};
			$pairs = array_values(array_filter($pairs, function ($p) use ($has) {
				$b = $p['b'];
				$o = $p['o'];
				return $has($b->no) || $has($b->total_pieces) || $has($b->total_gross)
					|| $has($b->total_volume) || $has($b->tanggal)
					|| ($o && ($has($o->smu) || $has($o->nama_agent)));
			}));
		}

		// 6) Urutan
		$field = ($orderCol !== null && !empty($this->orderable_btb[$orderCol]))
			? $this->orderable_btb[$orderCol] : null;

		$get = function ($p, $f) {
			if ($f === 'u.nama') {
				return $p['nama'];
			}
			[$t, $col] = explode('.', $f, 2);
			$row = ($t === 'b') ? $p['b'] : $p['o'];
			return $row ? ($row->$col ?? null) : null;
		};
		$tie = function ($a, $b) {
			$r = (int) $b['b']->uid <=> (int) $a['b']->uid;
			return $r !== 0 ? $r : ((int) ($a['o']->uid ?? 0) <=> (int) ($b['o']->uid ?? 0));
		};

		if ($field !== null) {
			$sign = $orderDir === 'ASC' ? 1 : -1;
			usort($pairs, function ($a, $b) use ($get, $field, $sign, $tie) {
				$r = $this->_btb_cmp($get($a, $field), $get($b, $field)) * $sign;
				return $r !== 0 ? $r : $tie($a, $b);
			});
		} else {
			// Default: o.out_p ASC (belum di-invoice di atas), lalu BTB terbaru
			usort($pairs, function ($a, $b) use ($get, $tie) {
				$r = $this->_btb_cmp($get($a, 'o.out_p'), $get($b, 'o.out_p'));
				return $r !== 0 ? $r : $tie($a, $b);
			});
		}

		$this->btb_cache = ['sig' => $sig, 'pairs' => $pairs];
		return $pairs;
	}

	public function get_datatables_btb()
	{
		$pairs = $this->_btb_pairs();

		if (isset($_POST['length']) && $_POST['length'] != -1) {
			$pairs = array_slice($pairs, max(0, intval($_POST['start'] ?? 0)), max(0, intval($_POST['length'])));
		}
		if (empty($pairs)) {
			return [];
		}

		// Data lengkap hanya untuk baris di halaman ini
		$b_uids = [];
		$o_uids = [];
		foreach ($pairs as $p) {
			$b_uids[] = $p['b']->uid;
			if ($p['o']) {
				$o_uids[] = $p['o']->uid;
			}
		}
		$b_full = [];
		foreach ($this->cb->where_in('uid', array_values(array_unique($b_uids)))->get('out_list_btb')->result_array() as $b) {
			$b_full[$b['uid']] = $b;
		}
		$o_full = [];
		if ($o_uids) {
			foreach (
				$this->cb->select('uid, smu, nama_agent, out_p, out_date, pesawat, jaster')
					->where_in('uid', array_values(array_unique($o_uids)))->get('out_list')->result() as $o
			) {
				$o_full[$o->uid] = $o;
			}
		}

		// Susunan kolom meniru SELECT lama:
		// o.smu, o.nama_agent, o.out_p, o.out_date, o.pesawat, b.*, u.nama, o.jaster as is_jaster
		$rows = [];
		foreach ($pairs as $p) {
			$o = $p['o'] ? ($o_full[$p['o']->uid] ?? null) : null;
			$row = [
				'smu'        => $o->smu ?? null,
				'nama_agent' => $o->nama_agent ?? null,
				'out_p'      => $o->out_p ?? null,
				'out_date'   => $o->out_date ?? null,
				'pesawat'    => $o->pesawat ?? null,
			];
			foreach ($b_full[$p['b']->uid] ?? (array) $p['b'] as $k => $v) {
				$row[$k] = $v; // b.* menimpa kolom bernama sama, seperti SQL lama
			}
			$row['nama']      = $p['nama'];
			$row['is_jaster'] = $o->jaster ?? null;
			$rows[] = (object) $row;
		}

		return $rows;
	}

	public function count_filtered_btb()
	{
		return count($this->_btb_pairs());
	}

	public function count_all_btb()
	{
		return $this->cb->count_all_results($this->table_btb);
	}

	// ====================================
	// DAFTAR INVOICE
	// ====================================

	private $table_invoice = 'out_billing';

	private $orderable_invoice = [
		0  => 'b.invoice_num',
		1  => 'b.no_invoice',
		2  => 'o.catg_smu',
		3  => 'o.smu',
		4  => 'o.nama_agent',
		5  => 'o.nama_pengirim',
		6  => 'b.total_pieces',
		7  => 'b.total_chargeable',
		8  => 'b.total',
		9  => 'b.total_setelah_pph',
		10  => 'b.tanggal_invoice',
		11  => 'b.jaster',
		12 => 'u.nama',
	];

	private function _base_query_invoice($agent = null, $pay = null, $jurnal = null)
	{

		$this->cb->select("
        o.smu, o.pesawat, o.catg_smu, o.jaster as is_jaster, o.nama_agent as list_agent, o.nama_pengirim as list_pengirim, b.*, u.nama as nama_kasir,
        IF(EXISTS(
            SELECT 1 FROM all_topup t
            WHERE t.billing_uid = b.uid
            AND t.asal_table = 'out_billing'
        ), 1, 0) AS has_topup,
        IF(
            b.pay_methode = 1
            AND NOT EXISTS(
                SELECT 1 FROM all_topup t
                WHERE t.billing_uid = b.uid
                AND t.asal_table = 'out_billing'
            ),
            1, 0
        ) AS is_warning
    ", FALSE)
			->from('out_billing b')
			->join('out_list o',  'o.bill_uid = b.uid',  'left')
			->join($this->db->database . '.users u',      'u.nip = b.user_kasir',    'left');
		if ($agent !== null && $agent !== '') {
			$this->cb->where('o.agent_uid', $agent);
		}
		if ($pay !== null && $pay !== '') {
			$this->cb->where('b.pay_status', $pay);
		}
		if ($jurnal !== null && $jurnal !== '') {
			$this->cb->where('b.jurnal_status', $jurnal);
		}
		// ->where('out_khusus !=', '1');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('b.invoice_num', $search)
				->or_like('b.no_invoice', $search)
				// ->or_like('b.catg_smu', $search)
				->or_like('o.smu', $search)
				->or_like('o.nama_agent', $search)
				->or_like('o.nama_pengirim', $search)
				->or_like('b.total_pieces', $search)
				->or_like('b.total_chargeable', $search)
				->or_like('b.total', $search)
				->or_like('b.tanggal_invoice', $search)
				->or_like('b.jaster', $search)
				->or_like('u.nama', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Prioritas paling atas: warning (pay_method=1 tapi belum ada topup)

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_invoice[$orderCol])) {
			$col = $this->orderable_invoice[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('b.post_date', 'DESC');
			$this->cb->order_by('is_warning', 'DESC');
			$this->cb->order_by('b.pay_status', 'ASC');
			$this->cb->order_by('b.jurnal_status', 'ASC');
			// $this->cb->order_by('has_topup', 'DESC');
			$this->cb->order_by('b.uid', 'DESC');
		}
	}

	public function get_datatables_invoice($agent, $pay, $jurnal)
	{
		$this->_base_query_invoice($agent, $pay, $jurnal);

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_invoice($agent, $pay, $jurnal)
	{
		$this->_base_query_invoice($agent, $pay, $jurnal);
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_invoice($agent, $pay, $jurnal)
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_invoice);
	}

	// =====================================================================
	// DAFTAR INVOICE (versi TANPA JOIN ke out_list)
	//
	// out_billing.uid (INT) vs out_list.bill_uid (VARCHAR) beda tipe, sehingga
	// "LEFT JOIN out_list o ON o.bill_uid = b.uid" tidak bisa pakai index
	// dan makan ~17 detik. Di sini out_list diambil dengan query terpisah
	// memakai WHERE bill_uid IN ('...') yang bisa pakai index.
	// =====================================================================

	/**
	 * Cari dulu (query terpisah) uid billing yang cocok dengan filter yang
	 * menyangkut out_list / users. Return:
	 *   ['agent' => null|array uid, 'ol_search' => array uid, 'nip_search' => array nip]
	 * PENTING: dipanggil SEBELUM query builder utama dimulai.
	 */
	private function _invoice_prefilter($agent, $search)
	{
		$pre = ['agent' => null, 'ol_search' => [], 'nip_search' => []];

		if ($agent !== null && $agent !== '') {
			$res = $this->cb->distinct()->select('bill_uid')
				->where('agent_uid', $agent)
				->where('bill_uid IS NOT NULL', NULL, FALSE)
				->get('out_list')->result();
			$pre['agent'] = array_column($res, 'bill_uid');
		}

		if ($search !== null && $search !== '') {
			$res = $this->cb->distinct()->select('bill_uid')
				->where('bill_uid IS NOT NULL', NULL, FALSE)
				->group_start()
				->like('smu', $search)
				->or_like('nama_agent', $search)
				->or_like('nama_pengirim', $search)
				->group_end()
				->get('out_list')->result();
			$pre['ol_search'] = array_column($res, 'bill_uid');

			$res = $this->db->select('nip')->like('nama', $search)->get('users')->result();
			$pre['nip_search'] = array_column($res, 'nip');
		}

		return $pre;
	}

	/**
	 * Pasang WHERE ke query out_billing b (tanpa join apa pun).
	 */
	private function _invoice_apply_filter($pre, $pay, $jurnal, $search)
	{
		if ($pay !== null && $pay !== '') {
			$this->cb->where('b.pay_status', $pay);
		}
		if ($jurnal !== null && $jurnal !== '') {
			$this->cb->where('b.jurnal_status', $jurnal);
		}

		if ($pre['agent'] !== null) {
			if (empty($pre['agent'])) {
				$this->cb->where('1 = 0', NULL, FALSE); // agent tidak punya invoice
			} else {
				$this->cb->where_in('b.uid', $pre['agent']);
			}
		}

		if ($search !== null && $search !== '') {
			$this->cb->group_start()
				->like('b.invoice_num', $search)
				->or_like('b.no_invoice', $search)
				->or_like('b.total_pieces', $search)
				->or_like('b.total_chargeable', $search)
				->or_like('b.total', $search)
				->or_like('b.tanggal_invoice', $search)
				->or_like('b.jaster', $search);
			if (!empty($pre['ol_search'])) {
				$this->cb->or_where_in('b.uid', $pre['ol_search']);     // smu / agent / pengirim
			}
			if (!empty($pre['nip_search'])) {
				$this->cb->or_where_in('b.user_kasir', $pre['nip_search']); // nama kasir
			}
			$this->cb->group_end();
		}
	}

	/**
	 * Ambil 1 halaman invoice.
	 * Pagination per INVOICE (out_billing). Kalau 1 invoice punya beberapa
	 * baris out_list, tetap ditampilkan beberapa baris seperti sebelumnya.
	 */
	public function get_page_invoice($agent, $pay, $jurnal, $search, $per_page, $offset)
	{
		$pre = $this->_invoice_prefilter($agent, $search);

		// 1) Kandidat invoice: kolom kecil saja, tanpa join -> cepat
		$this->cb->select('b.uid, b.pay_methode, b.pay_status, b.jurnal_status', FALSE)
			->from('out_billing b');
		$this->_invoice_apply_filter($pre, $pay, $jurnal, $search);
		$cand = $this->cb->get()->result();
		if (empty($cand)) {
			return [];
		}

		// 2) Billing yang sudah punya topup (1 query, tanpa join)
		$tp = $this->cb->distinct()->select('billing_uid')
			->where('asal_table', 'out_billing')
			->get('all_topup')->result();
		$topup_set = array_flip(array_map('strval', array_column($tp, 'billing_uid')));

		// 3) Urutan sama seperti sebelumnya:
		//    is_warning DESC, pay_status ASC, jurnal_status ASC, uid DESC
		foreach ($cand as $c) {
			$c->has_topup  = isset($topup_set[(string) $c->uid]) ? 1 : 0;
			$c->is_warning = ($c->pay_methode == 1 && !$c->has_topup) ? 1 : 0;
		}
		usort($cand, function ($a, $b) {
			return [$b->is_warning, (int) $a->pay_status, (int) $a->jurnal_status, (int) $b->uid]
				<=> [$a->is_warning, (int) $b->pay_status, (int) $b->jurnal_status, (int) $a->uid];
		});

		$page = array_slice($cand, (int) $offset, (int) $per_page);
		if (empty($page)) {
			return [];
		}
		$page_uids = array_map(function ($c) {
			return (string) $c->uid;
		}, $page);

		// 4) Data lengkap hanya untuk invoice di halaman ini
		$bills = [];
		foreach ($this->cb->where_in('uid', $page_uids)->get('out_billing')->result() as $b) {
			$bills[(string) $b->uid] = $b;
		}

		// out_list: WHERE bill_uid IN ('..') -> bisa pakai index (string vs varchar)
		$lists = [];
		$ol = $this->cb->select('uid, bill_uid, smu, pesawat, catg_smu, jaster, nama_agent, nama_pengirim')
			->where_in('bill_uid', $page_uids)
			->order_by('uid', 'ASC')
			->get('out_list')->result();
		foreach ($ol as $o) {
			$lists[(string) $o->bill_uid][] = $o;
		}

		// Nama kasir dari DB utama
		$nips = array_values(array_unique(array_filter(array_map(function ($b) {
			return $b->user_kasir;
		}, $bills))));
		$kasir_map = [];
		if (!empty($nips)) {
			foreach ($this->db->select('nip, nama')->where_in('nip', $nips)->get('users')->result() as $u) {
				$kasir_map[$u->nip] = $u->nama;
			}
		}

		// 5) Gabungkan, urutan kolom meniru SELECT lama:
		//    o.smu, o.pesawat, ..., b.*, nama_kasir, has_topup, is_warning
		$rows = [];
		foreach ($page as $c) {
			$uid = (string) $c->uid;
			if (!isset($bills[$uid])) {
				continue;
			}
			$b = $bills[$uid];
			$ol_rows = $lists[$uid] ?? [null]; // tanpa out_list tetap tampil (seperti LEFT JOIN)

			foreach ($ol_rows as $o) {
				$row = [
					'smu'           => $o->smu ?? null,
					'pesawat'       => $o->pesawat ?? null,
					'catg_smu'      => $o->catg_smu ?? null,
					'is_jaster'     => $o->jaster ?? null,
					'list_agent'    => $o->nama_agent ?? null,
					'list_pengirim' => $o->nama_pengirim ?? null,
				];
				foreach ((array) $b as $k => $v) {
					$row[$k] = $v; // b.* menimpa kolom bernama sama, seperti SQL lama
				}
				$row['nama_kasir'] = $kasir_map[$b->user_kasir] ?? null;
				$row['has_topup']  = $c->has_topup;
				$row['is_warning'] = $c->is_warning;

				$rows[] = (object) $row;
			}
		}

		return $rows;
	}

	/**
	 * Total invoice (per out_billing) untuk hitung jumlah halaman. Tanpa join.
	 */
	public function count_invoice($agent, $pay, $jurnal, $search)
	{
		$pre = $this->_invoice_prefilter($agent, $search);

		$this->cb->from('out_billing b');
		$this->_invoice_apply_filter($pre, $pay, $jurnal, $search);

		return (int) $this->cb->count_all_results();
	}


	// ====================================
	// DAFTAR BUKTI POTONG
	// ====================================

	private $table_bukti_potong = 'out_billing';

	private $orderable_bukti_potong = [
		0  => 'b.invoice_num',
		1  => 'b.no_invoice',
		2  => 'o.smu',
		3  => 'o.nama_agent',
		4  => 'o.nama_pengirim',
		5  => 'b.total_pph',
		6  => 'b.total_setelah_pph',
		7  => 'b.bukti_potong',
		8  => 'b.tanggal_invoice',
		9  => 'b.jaster',
		10 => 'u.nama',
	];

	private function _base_query_bukti_potong($agent = null, $pay = null, $jurnal = null)
	{

		$this->cb->select("
        o.smu, o.pesawat, o.catg_smu, o.jaster as is_jaster, o.nama_agent as list_agent, o.nama_pengirim as list_pengirim, b.*, u.nama as nama_kasir,
    ", FALSE)
			->from('out_billing b')
			->join('out_list o',  'o.bill_uid = b.uid',  'left')
			->join($this->db->database . '.users u',      'u.nip = b.user_kasir',    'left');
		$this->cb->where('b.is_pph_23', '1');

		if ($agent !== null && $agent !== '') {
			$this->cb->where('o.agent_uid', $agent);
		}
		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('b.invoice_num', $search)
				->or_like('b.no_invoice', $search)
				// ->or_like('b.catg_smu', $search)
				->or_like('o.smu', $search)
				->or_like('o.nama_agent', $search)
				->or_like('o.nama_pengirim', $search)
				->or_like('b.total_pph', $search)
				->or_like('b.total_setelah_pph', $search)
				->or_like('b.bukti_potong', $search)
				->or_like('b.tanggal_invoice', $search)
				->or_like('b.jaster', $search)
				->or_like('u.nama', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Prioritas paling atas: warning (pay_method=1 tapi belum ada topup)

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_bukti_potong[$orderCol])) {
			$col = $this->orderable_bukti_potong[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			$this->cb->order_by("(b.bukti_potong IS NULL OR b.bukti_potong = '')", 'DESC', FALSE);
			$this->cb->order_by('b.uid', 'DESC');
		}
	}

	public function get_datatables_bukti_potong($agent)
	{
		$this->_base_query_bukti_potong($agent);

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_bukti_potong($agent)
	{
		$this->_base_query_bukti_potong($agent);
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_bukti_potong($agent)
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_bukti_potong);
	}

	// ====================================
	// DAFTAR INVOICE KHUSUS
	// ====================================

	private $table_invoice_khusus = 'out_billing_inv_khusus';

	private $orderable_invoice_khusus = [
		0  => 'b.invoice_num',
		1  => 'b.no_invoice',
		2  => 'o.catg_smu',
		3  => 'o.smu',
		4  => 'b.nama_agent',
		5  => 'b.total_pieces',
		6  => 'b.total_chargeable',
		7  => 'b.total',
		8  => 'b.tanggal_invoice',
		9  => 'b.jaster',
		10 => 'u.nama',
	];

	private function _base_query_invoice_khusus()
	{
		$this->cb->select("
        o.smu,o.pesawat,o.catg_smu,o.jaster as is_jaster, b.*, u.nama as nama_kasir,
        IF(EXISTS(
            SELECT 1 FROM all_topup t
            WHERE t.billing_uid = b.uid
            AND t.asal_table = 'out_billing_inv_khusus'
        ), 1, 0) AS has_topup,
        IF(
            b.pay_methode = 1
            AND NOT EXISTS(
                SELECT 1 FROM all_topup t
                WHERE t.billing_uid = b.uid
                AND t.asal_table = 'out_billing_inv_khusus'
            ),
            1, 0
        ) AS is_warning
    ", FALSE)
			->from('out_billing_inv_khusus b')
			->join('out_list o',  'o.bill_khusus_uid = b.uid',  'left')
			->join($this->db->database . '.users u',      'u.nip = b.user_kasir',    'left');
		// ->where('out_khusus', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('b.invoice_num', $search)
				->or_like('b.no_invoice', $search)
				->or_like('o.catg_smu', $search)
				->or_like('o.smu', $search)
				->or_like('o.nama_agent', $search)
				->or_like('b.total_pieces', $search)
				->or_like('b.total_chargeable', $search)
				->or_like('b.total', $search)
				->or_like('b.tanggal_invoice', $search)
				->or_like('b.jaster', $search)
				->or_like('u.nama', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Prioritas paling atas: warning (pay_methode=1 tapi belum ada topup)
		$this->cb->order_by('is_warning', 'DESC');
		// $this->cb->order_by('has_topup', 'DESC');

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_invoice_khusus[$orderCol])) {
			$col = $this->orderable_invoice_khusus[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('is_warning', 'DESC');
			$this->cb->order_by('b.pay_status', 'ASC');
			$this->cb->order_by('b.jurnal_status', 'ASC');
			$this->cb->order_by('b.uid', 'DESC');
		}
	}

	public function get_datatables_invoice_khusus()
	{
		$this->_base_query_invoice_khusus();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_invoice_khusus()
	{
		$this->_base_query_invoice_khusus();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_invoice_khusus()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_invoice_khusus);
	}

	// ====================================
	// DAFTAR DEPOSIT
	// ====================================

	private $table_deposit = 'out_agent_deposit';

	private $orderable_deposit = [
		0  => 'a.uid',
		1  => 'a.kode',
		2  => 'a.nama',
		3  => 'a.telepon',
		4  => 't.saldo',
		5  => 't.status_limit',
	];

	private function _base_query_deposit()
	{
		// Definisikan perhitungan saldo murni (bisa menghasilkan nilai positif, nol, maupun negatif)
		$subquery_saldo = "(SELECT COALESCE(SUM(t.topup_saldo), 0) - COALESCE(SUM(t.usage_saldo), 0) FROM out_topup t WHERE t.agent_uid = a.uid)";

		$this->cb->select("
        a.uid, 
        a.kode, 
        a.nama, 
        a.telepon,
        $subquery_saldo AS saldo, -- Langsung gunakan hasil pengurangan agar bisa bernilai minus (-)
        IF($subquery_saldo > 5000000, 'Safe', 'Limit') AS status_limit
    ", FALSE);

		$this->cb->from('out_agent_deposit a');
		$this->cb->where('a.hold !=', '1');

		// Search (Perbaikan alias pencarian: gunakan alias 'a' karena from Anda adalah 'out_agent_deposit a')
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('a.kode', $search)
				->like('a.nama', $search)
				->or_like('a.telepon', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		if ($orderCol !== null && !empty($this->orderable_deposit[$orderCol])) {
			$col = $this->orderable_deposit[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_deposit()
	{
		$this->_base_query_deposit();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_deposit()
	{
		$this->_base_query_deposit();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_deposit()
	{
		// return $this->cb->count_all($this->table);
		$this->cb->from($this->table_deposit . ' a');
		$this->cb->where('a.hold !=', '1');

		return $this->cb->count_all_results();
	}

	// 1. Ambil Data Riwayat Berdasarkan Datatables Limit & Search
	// 1. Ambil data mentah secara ASC untuk dihitung Running Total di Controller
	public function get_riwayat_topup_raw($agent_uid, $termasuk_usage, $search = '')
	{
		$this->cb->select('billing_uid, kode, topup_saldo, usage_saldo, saldo as saldo_db, post_date');
		$this->cb->from('out_topup');
		$this->cb->where('agent_uid', $agent_uid);

		if ($termasuk_usage == 0) {
			$this->cb->where('kode !=', '');
			$this->cb->where('kode IS NOT NULL');
			$this->cb->where('topup_saldo >', 0);
		}

		if (!empty($search)) {
			$this->cb->group_start();
			$this->cb->like('kode', $search);
			$this->cb->group_end();
		}

		// WAJIB ASC agar perhitungan running total dari transaksi pertama benar
		$this->cb->order_by('post_date', 'ASC');
		return $this->cb->get()->result();
	}

	// 2. Hitung total data untuk keperluan pagination DataTables
	public function count_all_riwayat($agent_uid, $termasuk_usage)
	{
		$this->cb->from('out_topup');
		$this->cb->where('agent_uid', $agent_uid);
		if ($termasuk_usage == 0) {
			$this->cb->where('kode !=', '');
			$this->cb->where('topup_saldo >', 0);
		}
		return $this->cb->count_all_results();
	}

	// 3. Hitung Total Transaksi Setelah Ter-Filter Pencarian
	public function count_filtered_riwayat($agent_uid, $termasuk_usage, $search = '')
	{
		$this->cb->from('out_topup');
		$this->cb->where('agent_uid', $agent_uid);
		if ($termasuk_usage == 0) {
			$this->cb->where('kode !=', '');
			$this->cb->where('topup_saldo >', 0);
		}
		if (!empty($search)) {
			$this->cb->group_start();
			$this->cb->like('kode', $search);
			$this->cb->group_end();
		}
		return $this->cb->count_all_results();
	}

	// ====================================
	// DAFTAR AGENTS
	// ====================================

	private $table_agents = 'out_agent';

	private $orderable_agents = [
		0  => 'a.kode',
		1  => 'a.nama',
		2  => 'a.alamat',
		3  => 'a.telepon',
		4  => 'a.npwp',
		5  => 'user_name',
		6  => 'a.post_date',
		7  => 'a.hold',
	];

	private function _base_query_agents()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_agent a')
			->join($this->db->database . '.users u',      'u.nip = a.user',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('a.kode', $search)
				->or_like('a.nama', $search)
				->or_like('a.alamat', $search)
				->or_like('a.telepon', $search)
				// ->or_like('o.npwp', $search)
				->or_like('u.nama', $search)
				->or_like('a.post_date', $search)
				->or_like('a.hold', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_agents[$orderCol])) {
			$col = $this->orderable_agents[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_agents()
	{
		$this->_base_query_agents();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_agents()
	{
		$this->_base_query_agents();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_agents()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_agents);
	}

	public function insert_agent($data)
	{
		return $this->cb->insert('out_agent', $data);
	}

	public function update_agent($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_agent', $data);
	}

	// ====================================
	// DAFTAR AGENTS DEPOSIT
	// ====================================

	private $table_agents_deposit = 'out_agent_deposit';

	private $orderable_agents_deposit = [
		0  => 'a.kode',
		1  => 'a.nama',
		2  => 'a.alamat',
		3  => 'a.telepon',
		4  => 'a.npwp',
		5  => 'u.user_name',
		6  => 'a.post_date',
		7  => 'a.hold',
	];

	private function _base_query_agents_deposit()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_agent_deposit a')
			->join($this->db->database . '.users u',      'u.nip = a.user',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('a.kode', $search)
				->or_like('a.nama', $search)
				->or_like('a.alamat', $search)
				->or_like('a.telepon', $search)
				// ->or_like('o.npwp', $search)
				->or_like('u.user_name', $search)
				->or_like('a.post_date', $search)
				->or_like('a.hold', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_agents_deposit[$orderCol])) {
			$col = $this->orderable_agents_deposit[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_agents_deposit()
	{
		$this->_base_query_agents_deposit();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_agents_deposit()
	{
		$this->_base_query_agents_deposit();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_agents_deposit()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_agents_deposit);
	}

	public function insert_agent_deposit($data)
	{
		return $this->cb->insert('out_agent_deposit', $data);
	}

	public function update_agent_deposit($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_agent_deposit', $data);
	}

	// ====================================
	// DAFTAR PENGIRIM
	// ====================================

	private $table_pengirim = 'out_pengirim';

	private $orderable_pengirim = [
		0  => 'a.kode',
		1  => 'a.nama',
		2  => 'a.alamat',
		3  => 'a.telepon',
		5  => 'u.nama',
		6  => 'a.post_date',
		7  => 'a.status',
	];

	private function _base_query_pengirim()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_pengirim a')
			->join($this->db->database . '.users u',      'u.nip = a.user_code',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('a.kode', $search)
				->or_like('a.nama', $search)
				->or_like('a.alamat', $search)
				->or_like('a.telepon', $search)
				->or_like('u.nama', $search)
				->or_like('a.post_date', $search)
				->or_like('a.status', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_pengirim[$orderCol])) {
			$col = $this->orderable_pengirim[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_pengirim()
	{
		$this->_base_query_pengirim();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_pengirim()
	{
		$this->_base_query_pengirim();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_pengirim()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_pengirim);
	}

	public function insert_pengirim($data)
	{
		return $this->cb->insert('out_pengirim', $data);
	}

	public function update_pengirim($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_pengirim', $data);
	}

	// ====================================
	// DAFTAR TUJUAN
	// ====================================

	private $table_tujuan = 'out_tujuan';

	private $orderable_tujuan = [
		0  => 'a.kode',
		1  => 'a.kode_kota',
		2  => 'a.nama',
		3  => 'u.user_name',
		4  => 'a.post_date',
		// 5  => 'a.status',
	];

	private function _base_query_tujuan()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_tujuan a')
			->join($this->db->database . '.users u',      'u.nip = a.user_code',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('b.kode', $search)
				->or_like('a.kode_kota', $search)
				->or_like('a.nama', $search)
				->or_like('u.user_name', $search)
				->or_like('a.post_date', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_tujuan[$orderCol])) {
			$col = $this->orderable_tujuan[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_tujuan()
	{
		$this->_base_query_tujuan();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_tujuan()
	{
		$this->_base_query_tujuan();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_tujuan()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_tujuan);
	}

	public function insert_tujuan($data)
	{
		return $this->cb->insert('out_tujuan', $data);
	}

	public function update_tujuan($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_tujuan', $data);
	}
	// ====================================
	// DAFTAR AVSEC
	// ====================================

	private $table_avsec = 'out_avsec';

	private $orderable_avsec = [
		0  => 'a.kode',
		1  => 'a.nama',
		2  => 'a.alamat',
		3  => 'a.telepon',
		4  => 'u.user_name',
		5  => 'a.post_date',
		6  => 'a.hold',
	];

	private function _base_query_avsec()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_avsec a')
			->join($this->db->database . '.users u',      'u.nip = a.user',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('a.kode', $search)
				->or_like('a.nama', $search)
				->or_like('a.alamat', $search)
				->or_like('a.telepon', $search)
				->or_like('u.user_name', $search)
				->or_like('a.post_date', $search)
				->or_like('a.hold', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_avsec[$orderCol])) {
			$col = $this->orderable_avsec[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_avsec()
	{
		$this->_base_query_avsec();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_avsec()
	{
		$this->_base_query_avsec();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_avsec()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_avsec);
	}

	public function insert_avsec($data)
	{
		return $this->cb->insert('out_avsec', $data);
	}

	public function update_avsec($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_avsec', $data);
	}

	// ====================================
	// DAFTAR DRIVER
	// ====================================

	private $table_driver = 'out_driver';

	private $orderable_driver = [
		0  => 'a.kode',
		1  => 'a.nama',
		2  => 'a.alamat',
		3  => 'a.telepon',
		4  => 'u.user_name',
		5  => 'a.post_date',
		6  => 'a.hold',
	];

	private function _base_query_driver()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_driver a')
			->join($this->db->database . '.users u',      'u.nip = a.user',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('a.kode', $search)
				->or_like('a.nama', $search)
				->or_like('a.alamat', $search)
				->or_like('a.telepon', $search)
				->or_like('u.user_name', $search)
				->or_like('a.post_date', $search)
				->or_like('a.hold', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_driver[$orderCol])) {
			$col = $this->orderable_driver[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_driver()
	{
		$this->_base_query_driver();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_driver()
	{
		$this->_base_query_driver();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_driver()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_driver);
	}

	public function insert_driver($data)
	{
		return $this->cb->insert('out_driver', $data);
	}

	public function update_driver($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_driver', $data);
	}

	// ====================================
	// DAFTAR TRUCK
	// ====================================

	private $table_truck = 'out_truck';

	private $orderable_truck = [
		0  => 'a.kode',
		1  => 'a.merk',
		2  => 'a.no_polisi',
		3  => 'u.user_name',
		4  => 'a.post_date',
		5  => 'a.hold',
	];

	private function _base_query_truck()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_truck a')
			->join($this->db->database . '.users u',      'u.nip = a.user',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('a.kode', $search)
				->or_like('a.merk', $search)
				->or_like('a.no_polisi', $search)
				->or_like('u.user_name', $search)
				->or_like('a.post_date', $search)
				->or_like('a.hold', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_truck[$orderCol])) {
			$col = $this->orderable_truck[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_truck()
	{
		$this->_base_query_truck();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_truck()
	{
		$this->_base_query_truck();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_truck()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_truck);
	}

	public function insert_truck($data)
	{
		return $this->cb->insert('out_truck', $data);
	}

	public function update_truck($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_truck', $data);
	}

	// ====================================
	// DAFTAR KATEGORI
	// ====================================

	private $table_kategori_harga = 'out_bill_catg';

	private $orderable_kategori_harga = [
		0  => 'a.kode',
		1  => 'a.jenis_billing',
		2  => 'a.nama_billing',
		3  => 'a.csc',
		4  => 'a.kade',
		5  => 'a.sewa_gudang',
		6  => 'a.jasa_ra',
		7  => 'u.user_name',
		8  => 'a.post_date',
		9  => 'a.hold',
	];

	private function _base_query_kategori_harga()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_bill_catg a')
			->join($this->db->database . '.users u',      'u.nip = a.user',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()

				->like('a.kode', $search)
				->or_like('a.nama_billing', $search)
				->or_like('a.csc', $search)
				->or_like('a.kade', $search)
				->or_like('a.jasa_ra', $search)
				->or_like('u.user_name', $search)
				->or_like('a.post_date', $search)
				->or_like('a.hold', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_kategori_harga[$orderCol])) {
			$col = $this->orderable_kategori_harga[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_kategori_harga()
	{
		$this->_base_query_kategori_harga();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_kategori_harga()
	{
		$this->_base_query_kategori_harga();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_kategori_harga()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_kategori_harga);
	}

	public function insert_kategori_harga($data)
	{
		return $this->cb->insert('out_bill_catg', $data);
	}

	public function update_kategori_harga($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_bill_catg', $data);
	}

	// ====================================
	// DAFTAR KATEGORI KHUSUS
	// ====================================

	private $table_kategori_harga_khusus = 'out_bill_catg';

	private $orderable_kategori_harga_khusus = [
		0  => 'a.kode',
		1  => 'a.jenis_billing',
		2  => 'a.nama_billing',
		3  => 'a.csc',
		4  => 'a.cdc',
		5  => 'a.kade',
		6  => 'a.sewa_gudang',
		7  => 'a.jasa_ra',
		8  => 'a.ppn_gdg',
		9  => 'a.ppn_ra',
		10  => 'u.user_name',
		11 => 'a.post_date',
		12 => 'a.hold',
	];

	private function _base_query_kategori_harga_khusus()
	{
		$this->cb->select("
        a.*, u.nama as user_name
    ", FALSE)
			->from('out_bill_catg_inv_khusus a')
			->join($this->db->database . '.users u',      'u.nip = a.user',    'left');
		// ->where('btb_p !=', '1');
		// ->where('(is_do != 1 OR is_do IS NULL)');

		// Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()

				->like('a.kode', $search)
				->or_like('a.nama_billing', $search)
				->or_like('a.csc', $search)
				->or_like('a.cdc', $search)
				->or_like('a.kade', $search)
				->or_like('a.jasa_ra', $search)
				->or_like('a.ppn_gdg', $search)
				->or_like('a.ppn_ra', $search)
				->or_like('u.user_name', $search)
				->or_like('a.post_date', $search)
				->or_like('a.hold', $search)
				// ->or_like('o.koli_smu', $search)
				// ->or_like('o.gross_smu', $search)
				->group_end();
		}

		// Order
		$orderCol = $_POST['order'][0]['column'] ?? null;
		// $orderCol = null;
		if ($orderCol !== null && !empty($this->orderable_kategori_harga_khusus[$orderCol])) {
			$col = $this->orderable_kategori_harga_khusus[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			// $this->cb->order_by('o.tgl_masuk', 'DESC');
			$this->cb->order_by('a.kode', 'DESC');
		}
	}

	public function get_datatables_kategori_harga_khusus()
	{
		$this->_base_query_kategori_harga_khusus();

		if ($_POST['length'] != -1) {
			$this->cb->limit($_POST['length'], $_POST['start']);
		}

		return $this->cb->get()->result();
	}

	public function count_filtered_kategori_harga_khusus()
	{
		$this->_base_query_kategori_harga_khusus();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_kategori_harga_khusus()
	{
		// return $this->cb->count_all($this->table);
		return $this->cb->count_all_results($this->table_kategori_harga_khusus);
	}

	public function insert_kategori_harga_khusus($data)
	{
		return $this->cb->insert('out_bill_catg_inv_khusus', $data);
	}

	public function update_kategori_harga_khusus($data, $uid)
	{
		return $this->cb->where('uid', $uid)->update('out_bill_catg_inv_khusus', $data);
	}

	private $table_outbound_manifest = 'ra_csd';

	private $orderable_outbound_manifest = [
		0  => 'o.uid',
		1  => 'o.catg_smu',
		2  => 'o.smu',
		3  => 'o.tujuan',
		4  => 'o.post_date',
		5  => 'o.manifest_date',
		6  => 'o.loading_date',
		7  => 'o.fly_date',
		// 6 => 'o.fly_p',
	];

	// =========================================================================
	// BASE QUERY BUILDER (Menggabungkan ra_csd dan out_list)
	// =========================================================================
	private function _base_query_outbound_manifest()
	{

		$this->cb->select("
            o.*, b.pay_status, b.jurnal_status
        ", FALSE)
			->from('out_list o')
			->where('o.btb_p', '1')
			->join($this->db->database . '.users u', 'u.nip = o.user_in', 'left')
			->join('out_billing b', 'b.uid = o.bill_uid', 'left');

		// Logic Search
		if (!empty($_POST['search']['value'])) {
			$search = $_POST['search']['value'];
			$this->cb->group_start()
				->like('o.smu', $search)
				->or_like('o.tujuan', $search)
				->or_like('o.jumlah', $search)
				->or_like('o.gross', $search)
				->or_like('o.volume', $search)
				->or_like('o.nama_pengirim', $search)
				->or_like('o.post_date', $search)
				->group_end();
		}

		// Logic Sorting Kolom Datatable
		$orderCol = $_POST['order'][0]['column'] ?? null;
		if ($orderCol !== null && !empty($this->orderable_outbound_manifest[$orderCol])) {
			$col = $this->orderable_outbound_manifest[$orderCol];
			$dir = ($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
			$this->cb->order_by($col, $dir);
		} else {
			$this->cb->order_by("o.fly_p", "ASC");
			$this->cb->order_by("o.uid", "DESC");
		}
	}

	// =========================================================================
	// DATATABLE GET DATA METHOD
	// =========================================================================
	public function get_datatables_outbound_manifest()
	{
		$this->_base_query_outbound_manifest();

		if (isset($_POST['length']) && $_POST['length'] != -1) {
			$this->cb->limit(intval($_POST['length']), intval($_POST['start']));
		}

		return $this->cb->get()->result();
	}

	// =========================================================================
	// DATATABLE COUNT METHODS
	// =========================================================================
	public function count_filtered_outbound_manifest()
	{
		$this->_base_query_outbound_manifest();
		return (int) $this->cb->count_all_results(); // COUNT(*) di MySQL, bukan tarik semua baris ke PHP
	}

	public function count_all_outbound_manifest()
	{
		$this->cb->from('ra_csd c')
			->join('out_list o', 'c.smu_uid = o.uid', 'inner');
		return $this->cb->count_all_results();
	}


	// =========================================================================
	// REKAP TONASE (SMU) PER BULAN / PER HARI
	// =========================================================================

	private $tonase_date_expr = "o.in_date";

	/** Angka aman: string kosong/NULL dianggap 0, lalu di-SUM. */
	private function _tonase_sum($col)
	{
		return "COALESCE(SUM(CAST(NULLIF(TRIM($col), '') AS DECIMAL(15,2))), 0)";
	}

	/** Semua filter (tahun, bulan, rentang tanggal, pesawat, agent, periode). */
	private function _tonase_where(array $f)
	{
		$d = $this->tonase_date_expr;

		$this->cb->where("$d IS NOT NULL AND $d != ''", NULL, FALSE);

		if (!empty($f['tahun'])) {
			$this->cb->where("LEFT($d, 4) = " . $this->cb->escape($f['tahun']), NULL, FALSE);
		}
		if (!empty($f['bulan'])) {
			$this->cb->where("SUBSTRING($d, 5, 2) = " . $this->cb->escape($f['bulan']), NULL, FALSE);
		}
		if (!empty($f['dari'])) {
			$this->cb->where("LEFT($d, 8) >= " . $this->cb->escape($f['dari']), NULL, FALSE);
		}
		if (!empty($f['sampai'])) {
			$this->cb->where("LEFT($d, 8) <= " . $this->cb->escape($f['sampai']), NULL, FALSE);
		}

		// null = semua, '' = SMU yang pesawatnya kosong
		if ($f['pesawat'] !== null) {
			$this->cb->where("COALESCE(o.pesawat, '') = " . $this->cb->escape($f['pesawat']), NULL, FALSE);
		}
		// null = semua, 0 = SMU tanpa agent
		if ($f['agent'] !== null) {
			$this->cb->where("COALESCE(o.agent_uid, 0) = " . (int) $f['agent'], NULL, FALSE);
		}

		// Periode yang diklik: 6 digit (Ym) atau 8 digit (Ymd)
		if (!empty($f['periode'])) {
			$len = strlen($f['periode']);
			$this->cb->where("LEFT($d, $len) = " . $this->cb->escape($f['periode']), NULL, FALSE);
		}
	}

	/**
	 * Rekap per bulan / per hari, bisa dipisah per pesawat, per agent, atau keduanya.
	 * $f['group'] : none | pesawat | agent | both
	 * $f['per']   : bulan | hari
	 */
	public function get_rekap_tonase(array $f)
	{
		$d   = $this->tonase_date_expr;
		$len = ($f['per'] === 'hari') ? 8 : 6;

		$select = "LEFT($d, $len) AS periode,
			COUNT(o.uid) AS jml_smu,
			" . $this->_tonase_sum('o.jumlah') . " AS total_koli,
			" . $this->_tonase_sum('o.gross') . " AS total_gross,
			" . $this->_tonase_sum('o.volume') . " AS total_volume,
			" . $this->_tonase_sum('o.chargeable') . " AS total_chargeable";

		$group = ["LEFT($d, $len)"];
		$order = ["periode DESC"];

		if (in_array($f['group'], ['pesawat', 'both'], true)) {
			$select .= ", COALESCE(o.pesawat, '') AS pesawat";
			$group[]  = "COALESCE(o.pesawat, '')";
			$order[]  = "pesawat ASC";
		}
		if (in_array($f['group'], ['agent', 'both'], true)) {
			$select .= ", COALESCE(o.agent_uid, 0) AS agent_uid, MAX(o.nama_agent) AS nama_agent";
			$group[]  = "COALESCE(o.agent_uid, 0)";
			$order[]  = "nama_agent ASC";
		}

		$this->cb->select($select, FALSE)->from('out_list o');
		$this->_tonase_where($f);
		$this->cb->group_by(implode(', ', $group), FALSE);
		$this->cb->order_by(implode(', ', $order), '', FALSE);

		return $this->cb->get()->result();
	}

	/** Daftar SMU di balik satu baris rekap. */
	public function get_detail_tonase(array $f)
	{
		$this->cb->select('o.uid, o.catg_smu, o.jaster, o.smu, o.in_date, o.tanggal_terbang, o.tujuan, o.pesawat,
			o.no_pesawat, o.nama_agent, o.nama_pengirim, o.komoditi,
			o.jumlah, o.gross, o.volume, o.chargeable')
			->from('out_list o');
		$this->_tonase_where($f);
		$this->cb->order_by('o.in_date', 'ASC');
		$this->cb->order_by('o.smu', 'ASC');

		return $this->cb->get()->result();
	}

	/** Tahun yang punya data, untuk dropdown. */
	public function get_tahun_tonase()
	{
		$d = $this->tonase_date_expr;
		return $this->cb->select("DISTINCT LEFT($d, 4) AS tahun", FALSE)
			->from('out_list o')
			->where("$d IS NOT NULL AND $d != ''", NULL, FALSE)
			->order_by('tahun', 'DESC')
			->get()->result();
	}

	/**
	 * Data lengkap untuk export Excel (sheet Detail SMU).
	 * Memakai filter yang sama persis dengan halaman rekap.
	 */
	public function get_export_tonase(array $f)
	{
		$this->cb->select("o.*,
				b.no AS no_btb,
				COALESCE(NULLIF(a.nama, ''), o.nama_agent) AS agent_nama,
				u1.nama AS user1_nama,
				u2.nama AS user2_nama", FALSE)
			->from('out_list o')
			->join('out_list_btb b', 'b.uid = o.btb_uid', 'left')
			->join('out_agent a', 'a.uid = o.agent_uid', 'left')
			->join($this->db->database . '.users u1', 'u1.nip = o.user_in', 'left')
			->join($this->db->database . '.users u2', 'u2.nip = o.user_gdg_via_ra', 'left');

		$this->_tonase_where($f);
		$this->cb->order_by('o.in_date', 'ASC');
		$this->cb->order_by('o.smu', 'ASC');

		return $this->cb->get()->result_array();
	}
}
