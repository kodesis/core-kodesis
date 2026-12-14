<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Customer extends CI_Controller
{

	public function __construct()
	{
		parent::__construct();
		$this->load->library(['session', 'pagination']);
		$this->load->helper(['string', 'url', 'date']);
		$this->load->model('M_Customer');
		$this->load->library('pagination');

		$this->cb = $this->load->database('corebank', TRUE);

		if (!$this->session->userdata('nip')) {
			redirect('login');
		}
	}

	public function index()
	{
		$nip = $this->session->userdata('nip');
		$sql = "SELECT COUNT(Id) FROM memo WHERE (nip_kpd LIKE '%$nip%' OR nip_cc LIKE '%$nip%') AND (`read` NOT LIKE '%$nip%');";
		$query = $this->db->query($sql);
		$res2 = $query->result_array();
		$result = $res2[0]['COUNT(Id)'];

		$sql2 = "SELECT COUNT(id) FROM task WHERE (`member` LIKE '%$nip%' or `pic` like '%$nip%') and activity='1'";
		$query2 = $this->db->query($sql2);
		$res2 = $query2->result_array();
		$result2 = $res2[0]['COUNT(id)'];

		// Pagination
		$search = htmlspecialchars($this->input->get('search') ?? '', ENT_QUOTES, 'UTF-8');
		$config['base_url'] = base_url('customer');
		$config['total_rows'] = $this->M_Customer->countListCustomer($search);
		$config['per_page'] = 10;
		$config['uri_segment'] = 3;
		$config['num_links'] = 3;
		$config['enable_query_strings'] = TRUE;
		$config['page_query_string'] = TRUE;
		$config['use_page_numbers'] = TRUE;
		$config['reuse_query_string'] = TRUE;
		$config['query_string_segment'] = 'page';

		// Bootstrap style pagination
		$config['full_tag_open'] = '<ul class="pagination">';
		$config['full_tag_close'] = '</ul>';
		$config['first_link'] = false;
		$config['last_link'] = false;
		$config['first_tag_open'] = '<li>';
		$config['first_tag_close'] = '</li>';
		$config['prev_link'] = '«';
		$config['prev_tag_open'] = '<li class="prev">';
		$config['prev_tag_close'] = '</li>';
		$config['next_link'] = '»';
		$config['next_tag_open'] = '<li>';
		$config['next_tag_close'] = '</li>';
		$config['last_tag_open'] = '<li>';
		$config['last_tag_close'] = '</li>';
		$config['cur_tag_open'] = '<li class="active"><a href="#">';
		$config['cur_tag_close'] = '</a></li>';
		$config['num_tag_open'] = '<li>';
		$config['num_tag_close'] = '</li>';

		// Initialize paginaton
		$this->pagination->initialize($config);
		$page = ($this->input->get('page')) ? (($this->input->get('page') - 1) * $config['per_page']) : 0;
		$data['pagination'] = $this->pagination->create_links();

		$data['count_inbox'] = $result;
		$data['count_inbox2'] = $result2;

		$data['title'] = "Customer";

		$data['customers'] = $this->M_Customer->customer($config['per_page'], $page, $search);

		$this->load->view('customer', $data);
	}

	public function store()
	{
		$nama_customer = $this->input->post('nama_customer');
		$slug = url_title($nama_customer, 'dash', true);

		$data = [
			'nama_customer' => strtoupper($nama_customer),
			'alamat_customer' => $this->input->post('alamat_customer'),
			'telepon_customer' => $this->input->post('telepon_customer'),
			'status_customer' => $this->input->post('status_customer'),
			'slug' => $slug,
			'id_cabang' => $this->session->userdata('kode_cabang'),
		];

		// echo '<pre>';
		// print_r($data);
		// echo '</pre>';
		// exit;
		$old_slug = $this->uri->segment(3);

		// print_r($old_slug);
		// exit;

		if ($old_slug) {
			$this->M_Customer->update($data, $old_slug);

			$this->session->set_flashdata('message_name', 'The customer has been successfully updated.');
		} else {
			if ($this->M_Customer->is_available($slug)) {
				$this->session->set_flashdata('message_error', 'Customer ' . $nama_customer . ' sudah ada.');
			} else {
				$this->M_Customer->insert($data);

				$this->session->set_flashdata('message_name', 'The customer has been successfully added.');
			}
		}

		redirect("customer");
	}

	public function edit($id)
	{
		$id = $this->uri->segment(4);

		$data = [
			'title' => 'Edit Category',
			'pages' => 'dashboard/pages/category/v_add_category',
			'category' => $this->M_Category->detail_category($id),
			'user' => $this->db->get_where('user', ['email' => $this->session->userdata('email')])->row_array()
		];

		$this->load->view('dashboard/index', $data);
	}
}
