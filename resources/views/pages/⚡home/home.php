<?php

declare(strict_types=1);

use App\Enums\CategoryTypeEnum;
use App\Enums\IncomeSourceEnum;
use App\Enums\TransactionTypeEnum;
use App\Enums\WalletStatusEnum;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\Wallet;
use App\Services\TransactionService;
use App\Services\TransferService;
use App\Services\WalletService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

new
#[Title('Home - Kantong Utama')]
class extends Component
{
    use Interactions;

    public Wallet $wallet;

    /* Filter Riwayat Mutasi Kantong Utama */
    public string $search = '';
    public ?string $flowFilter = '';
    public ?string $monthFilter = '';
    public ?int $categoryFilter = null;

    /* Tanggal grup yang sedang dibuka rincian per kategorinya */
    public ?string $expandedDate = null;

    /* Modal State */
    public bool $incomeModal = false;
    public bool $expenseModal = false;
    public bool $transferModal = false;

    /* Form Tambah Uang (Langsung atau Ambil dari Kantong Lain) */
    public string $income_source_type = 'direct';
    public ?int $income_source_wallet_id = null;
    public ?int $income_category_id = null;
    public string|int|float $income_amount = '';
    public string $income_date = '';
    public string $income_description = '';

    /* Form Pengeluaran */
    public array $expense_items = [];
    public string $expense_date = '';

    /* Form Pindah Uang ke Kantong Lain */
    public ?int $transfer_destination_wallet_id = null;
    public string|int|float $transfer_amount = '';
    public string $transfer_date = '';
    public string $transfer_description = '';

    /* Form Ubah Transaksi (pemasukan/pengeluaran) */
    public bool $editTransactionModal = false;
    #[Locked]
    public ?int $editTransactionId = null;
    public string $edit_tx_type = '';
    public ?int $edit_tx_category_id = null;
    public string|int|float $edit_tx_amount = '';
    public string $edit_tx_date = '';
    public string $edit_tx_description = '';

    /**
     * Inisialisasi halaman Home dengan kantong utama keluarga.
     */
    public function mount(WalletService $walletService): void
    {
        $this->wallet = $walletService->getPrimaryWallet(Auth::id());
        $this->monthFilter = now()->format('Y-m');
        $now = now()->format('Y-m-d');
        $this->income_date = $now;
        $this->expense_date = $now;
        $this->transfer_date = $now;
    }

    /**
     * Berpindah ke riwayat transaksi bulan sebelumnya.
     */
    public function previousMonth(): void
    {
        $this->expandedDate = null;
        $this->monthFilter = Carbon::createFromFormat('Y-m', $this->monthFilter ?: now()->format('Y-m'))
            ->subMonthNoOverflow()
            ->format('Y-m');
    }

    /**
     * Berpindah ke riwayat transaksi bulan berikutnya (maksimal bulan berjalan).
     */
    public function nextMonth(): void
    {
        $this->expandedDate = null;
        $currentMonth = now()->format('Y-m');
        $targetMonth = Carbon::createFromFormat('Y-m', $this->monthFilter ?: $currentMonth)
            ->addMonthNoOverflow()
            ->format('Y-m');

        if ($targetMonth > $currentMonth) {
            return;
        }

        $this->monthFilter = $targetMonth;
    }

    /**
     * Mengatur filter cepat aliran dana.
     */
    public function setFlowFilter(string $flow): void
    {
        $this->flowFilter = $flow;
        $this->expandedDate = null;
    }

    /**
     * Membuka atau menutup rincian jumlah per kategori pada suatu tanggal.
     */
    public function toggleDateDetail(string $date): void
    {
        $this->expandedDate = $this->expandedDate === $date ? null : $date;
    }

    /**
     * Mengosongkan seluruh filter riwayat transaksi dan kembali ke bulan berjalan.
     */
    public function resetFilters(): void
    {
        $this->search = '';
        $this->flowFilter = '';
        $this->monthFilter = now()->format('Y-m');
        $this->categoryFilter = null;
        $this->expandedDate = null;
    }

    /**
     * Membuka modal tambah uang ke kantong utama.
     */
    public function openIncomeModal(string $sourceType = 'direct'): void
    {
        $defaultIncomeCat = TransactionCategory::query()
            ->where('type', CategoryTypeEnum::INCOME->value)
            ->orderBy('is_default', 'desc')
            ->orderBy('name')
            ->first();

        $this->income_source_type = $sourceType;
        $this->income_source_wallet_id = null;
        $this->income_category_id = $defaultIncomeCat?->id;
        $this->income_amount = '';
        $this->income_date = now()->format('Y-m-d');
        $this->income_description = '';
        $this->incomeModal = true;
    }

    /**
     * Menyimpan transaksi tambah uang ke kantong utama.
     */
    public function saveIncome(
        TransactionService $transactionService,
        TransferService $transferService
    ): void {
        if ($this->income_source_type === IncomeSourceEnum::FROM_POCKET->value) {
            $this->validate([
                'income_source_wallet_id' => ['required', 'integer', 'exists:wallets,id'],
                'income_amount' => ['required', 'numeric', 'gt:0'],
                'income_date' => ['required', 'date'],
                'income_description' => ['nullable', 'string', 'max:255'],
            ], [
                'income_source_wallet_id.required' => 'Pilih kantong sumber dana terlebih dahulu.',
                'income_amount.required' => 'Nominal uang wajib diisi.',
                'income_amount.gt' => 'Nominal uang harus lebih dari Rp0.',
                'income_date.required' => 'Tanggal transaksi wajib diisi.',
            ]);

            try {
                $transferService->executeTransfer([
                    'user_id' => (int) Auth::id(),
                    'source_wallet_id' => (int) $this->income_source_wallet_id,
                    'destination_wallet_id' => $this->wallet->id,
                    'amount' => (float) $this->income_amount,
                    'description' => $this->income_description ?: sprintf('Ambil dana dari %s', Wallet::find($this->income_source_wallet_id)?->name ?? 'Kantong Lain'),
                    'transaction_date' => $this->income_date,
                    'idempotency_key' => 'trf-in-' . (string) Str::uuid(),
                ]);

                $this->wallet->refresh();
                $this->incomeModal = false;
                $this->toast()->success('Berhasil!', 'Dana berhasil dipindahkan ke kantong utama.');
            } catch (\Throwable $e) {
                throw ValidationException::withMessages([
                    'income_amount' => $e->getMessage(),
                ]);
            }

            return;
        }

        $this->validate([
            'income_category_id' => ['nullable', 'integer', 'exists:transaction_categories,id'],
            'income_amount' => ['required', 'numeric', 'gt:0'],
            'income_date' => ['required', 'date'],
            'income_description' => ['nullable', 'string', 'max:255'],
        ], [
            'income_amount.required' => 'Nominal uang masuk wajib diisi.',
            'income_amount.gt' => 'Nominal uang masuk harus lebih dari Rp0.',
            'income_date.required' => 'Tanggal transaksi wajib diisi.',
        ]);

        try {
            $transactionService->createIncomeTransaction([
                'user_id' => (int) Auth::id(),
                'wallet_id' => $this->wallet->id,
                'category_id' => $this->income_category_id ? (int) $this->income_category_id : null,
                'amount' => (float) $this->income_amount,
                'description' => $this->income_description ?: 'Pemasukan ke ' . $this->wallet->name,
                'transaction_date' => $this->income_date,
                'idempotency_key' => 'inc-' . (string) Str::uuid(),
            ]);

            $this->wallet->refresh();
            $this->incomeModal = false;
            $this->toast()->success('Berhasil!', 'Pemasukan ke kantong utama berhasil dicatat.');
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'income_amount' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Membuka modal catat pengeluaran dari kantong utama.
     */
    public function openExpenseModal(): void
    {
        $this->resetValidation();
        $this->expense_date = now()->format('Y-m-d');
        $this->resetExpenseItems();
        $this->expenseModal = true;
    }

    /**
     * Menetapkan tanggal pengeluaran ke hari ini.
     */
    public function setExpenseDateToday(): void
    {
        $this->expense_date = now()->format('Y-m-d');
        $this->resetValidation();
    }

    /**
     * Menetapkan tanggal pengeluaran ke kemarin.
     */
    public function setExpenseDateYesterday(): void
    {
        $this->expense_date = now()->subDay()->format('Y-m-d');
        $this->resetValidation();
    }

    /**
     * Menambah satu baris rincian pengeluaran kosong.
     */
    public function addExpenseItem(): void
    {
        $this->expense_items[] = $this->blankExpenseItem();
        $this->resetValidation();
    }

    /**
     * Menghapus satu baris rincian pengeluaran berdasarkan indeksnya.
     */
    public function removeExpenseItem(int $index): void
    {
        if (!array_key_exists($index, $this->expense_items) || count($this->expense_items) <= 1) {
            return;
        }

        unset($this->expense_items[$index]);
        $this->expense_items = array_values($this->expense_items);
        $this->resetValidation();
    }

    /**
     * Menyimpan semua rincian pengeluaran dari kantong utama secara atomik.
     */
    public function saveExpense(TransactionService $transactionService): void
    {
        $filledItems = $this->filledExpenseItems();
        $validated = Validator::make([
            'expense_date' => $this->expense_date,
            'expense_items' => $filledItems,
        ], [
            'expense_date' => ['required', 'date'],
            'expense_items' => ['required', 'array', 'min:1'],
            'expense_items.*.category_id' => [
                'required',
                'integer',
                Rule::exists('transaction_categories', 'id')->where('type', CategoryTypeEnum::EXPENSE->value),
            ],
            'expense_items.*.amount' => ['required', 'numeric', 'gt:0'],
            'expense_items.*.description' => ['nullable', 'string', 'max:255'],
        ], [
            'expense_date.required' => 'Tanggal transaksi wajib diisi.',
            'expense_items.required' => 'Minimal satu rincian pengeluaran wajib diisi.',
            'expense_items.min' => 'Minimal satu rincian pengeluaran wajib diisi.',
            'expense_items.*.category_id.required' => 'Jenis pengeluaran wajib dipilih.',
            'expense_items.*.category_id.integer' => 'Jenis pengeluaran tidak valid.',
            'expense_items.*.category_id.exists' => 'Jenis pengeluaran tidak valid.',
            'expense_items.*.amount.required' => 'Nominal pengeluaran wajib diisi.',
            'expense_items.*.amount.numeric' => 'Nominal pengeluaran harus berupa angka.',
            'expense_items.*.amount.gt' => 'Nominal pengeluaran harus lebih dari Rp0.',
            'expense_items.*.description.max' => 'Keterangan pengeluaran maksimal 255 karakter.',
        ])->validate();

        try {
            DB::transaction(function () use ($validated, $transactionService): void {
                foreach ($validated['expense_items'] as $item) {
                    $transactionService->createExpenseTransaction([
                        'user_id' => (int) Auth::id(),
                        'wallet_id' => $this->wallet->id,
                        'category_id' => (int) $item['category_id'],
                        'amount' => (float) $item['amount'],
                        'description' => $item['description'] ?: 'Pengeluaran dari ' . $this->wallet->name,
                        'transaction_date' => $this->expense_date,
                        'idempotency_key' => 'exp-' . (string) Str::uuid(),
                    ]);
                }
            });

            $this->wallet->refresh();
            $this->expenseModal = false;
            $this->toast()->success('Berhasil!', sprintf('%d pengeluaran berhasil dicatat.', count($validated['expense_items'])));
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'expense_items' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Menyiapkan satu baris rincian pengeluaran kosong saat modal dibuka.
     */
    private function resetExpenseItems(): void
    {
        $this->expense_items = [$this->blankExpenseItem()];
    }

    /**
     * Menghasilkan satu baris rincian pengeluaran kosong dengan jenis bawaan Makanan.
     *
     * @return array{category_id: ?int, amount: string, description: string}
     */
    private function blankExpenseItem(): array
    {
        return [
            'category_id' => $this->defaultExpenseCategoryId(),
            'amount' => '',
            'description' => '',
        ];
    }

    /**
     * Menentukan kategori pengeluaran bawaan, mengutamakan Makanan bila tersedia.
     */
    private function defaultExpenseCategoryId(): ?int
    {
        $preferredId = TransactionCategory::query()
            ->where('type', CategoryTypeEnum::EXPENSE->value)
            ->where('name', 'Makanan')
            ->value('id');

        if ($preferredId !== null) {
            return (int) $preferredId;
        }

        $fallbackId = TransactionCategory::query()
            ->where('type', CategoryTypeEnum::EXPENSE->value)
            ->orderBy('is_default', 'desc')
            ->orderBy('name')
            ->value('id');

        return $fallbackId !== null ? (int) $fallbackId : null;
    }

    /**
     * Menyaring rincian yang benar-benar diisi, dengan indeks aslinya dipertahankan.
     *
     * @return array<int|string, array<string, mixed>>
     */
    private function filledExpenseItems(): array
    {
        return array_filter(
            $this->expense_items,
            static function (mixed $item): bool {
                if (!is_array($item)) {
                    return false;
                }

                return trim((string) ($item['amount'] ?? '')) !== ''
                    || trim((string) ($item['description'] ?? '')) !== '';
            }
        );
    }

    /**
     * Membuka modal pindah uang dari kantong utama ke kantong lain.
     */
    public function openTransferModal(): void
    {
        $this->transfer_destination_wallet_id = null;
        $this->transfer_amount = '';
        $this->transfer_date = now()->format('Y-m-d');
        $this->transfer_description = '';
        $this->transferModal = true;
    }

    /**
     * Menyimpan transaksi pindah uang ke kantong lain.
     */
    public function saveTransfer(TransferService $transferService): void
    {
        $this->validate([
            'transfer_destination_wallet_id' => ['required', 'integer', 'exists:wallets,id'],
            'transfer_amount' => ['required', 'numeric', 'gt:0'],
            'transfer_date' => ['required', 'date'],
            'transfer_description' => ['nullable', 'string', 'max:255'],
        ], [
            'transfer_destination_wallet_id.required' => 'Pilih kantong tujuan terlebih dahulu.',
            'transfer_amount.required' => 'Nominal pindah uang wajib diisi.',
            'transfer_amount.gt' => 'Nominal pindah uang harus lebih dari Rp0.',
            'transfer_date.required' => 'Tanggal transaksi wajib diisi.',
        ]);

        try {
            $transferService->executeTransfer([
                'user_id' => (int) Auth::id(),
                'source_wallet_id' => $this->wallet->id,
                'destination_wallet_id' => (int) $this->transfer_destination_wallet_id,
                'amount' => (float) $this->transfer_amount,
                'description' => $this->transfer_description ?: sprintf('Pindah uang ke %s', Wallet::find($this->transfer_destination_wallet_id)?->name ?? 'Kantong Lain'),
                'transaction_date' => $this->transfer_date,
                'idempotency_key' => 'trf-' . (string) Str::uuid(),
            ]);

            $this->wallet->refresh();
            $this->transferModal = false;
            $this->toast()->success('Berhasil!', 'Uang berhasil dipindahkan ke kantong tujuan.');
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'transfer_amount' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Opsi kategori sesuai jenis transaksi yang sedang diubah.
     *
     * @return array<int, array{label: string, value: int}>
     */
    #[Computed]
    public function editTxCategoryOptions(): array
    {
        $type = $this->edit_tx_type === TransactionTypeEnum::EXPENSE->value
            ? CategoryTypeEnum::EXPENSE
            : CategoryTypeEnum::INCOME;

        return TransactionCategory::query()
            ->where('type', $type)
            ->orderBy('name')
            ->get()
            ->map(fn (TransactionCategory $c): array => [
                'label' => $c->name,
                'value' => $c->id,
            ])
            ->values()
            ->all();
    }

    /**
     * Membuka modal ubah transaksi pemasukan/pengeluaran.
     */
    public function openEditTransaction(int $transactionId): void
    {
        $tx = Transaction::query()
            ->where('wallet_id', $this->wallet->id)
            ->find($transactionId);

        if ($tx === null) {
            return;
        }

        if (in_array($tx->type, [TransactionTypeEnum::TRANSFER_IN, TransactionTypeEnum::TRANSFER_OUT], true)
            || !empty($tx->transfer_reference)) {
            $this->toast()->warning('Tidak Bisa Diubah', 'Transaksi pindah uang tidak dapat diubah. Hapus lalu catat ulang jika perlu.');
            return;
        }

        $this->resetValidation();
        $this->editTransactionId = $tx->id;
        $this->edit_tx_type = $tx->type instanceof TransactionTypeEnum ? $tx->type->value : (string) $tx->type;
        $this->edit_tx_category_id = $tx->category_id;
        $this->edit_tx_amount = (float) $tx->amount;
        $this->edit_tx_date = $tx->transaction_date?->format('Y-m-d') ?? now()->format('Y-m-d');
        $this->edit_tx_description = (string) $tx->description;
        unset($this->editTxCategoryOptions);
        $this->editTransactionModal = true;
    }

    /**
     * Menyimpan perubahan transaksi pemasukan/pengeluaran.
     */
    public function saveEditTransaction(TransactionService $transactionService): void
    {
        $validated = $this->validate([
            'editTransactionId' => ['required', 'integer'],
            'edit_tx_category_id' => ['nullable', 'integer'],
            'edit_tx_amount' => ['required', 'numeric', 'gt:0'],
            'edit_tx_date' => ['required', 'date'],
            'edit_tx_description' => ['required', 'string', 'max:190'],
        ], [
            'edit_tx_amount.required' => 'Nominal transaksi wajib diisi.',
            'edit_tx_amount.gt' => 'Nominal harus lebih besar dari Rp0.',
            'edit_tx_description.required' => 'Keterangan transaksi wajib diisi.',
            'edit_tx_date.required' => 'Tanggal transaksi wajib diisi.',
        ]);

        try {
            $transaction = Transaction::query()
                ->where('wallet_id', $this->wallet->id)
                ->findOrFail((int) $validated['editTransactionId']);

            $transactionService->updateTransaction($transaction->id, [
                'category_id' => $validated['edit_tx_category_id'] ? (int) $validated['edit_tx_category_id'] : null,
                'amount' => $validated['edit_tx_amount'],
                'transaction_date' => $validated['edit_tx_date'],
                'description' => $validated['edit_tx_description'],
            ]);

            $this->editTransactionModal = false;
            $this->wallet->refresh();
            unset($this->transactions, $this->walletStats);
            $this->toast()->success('Berhasil!', 'Transaksi berhasil diperbarui.');
        } catch (\Throwable $e) {
            $this->addError('edit_tx_amount', $e->getMessage());
        }
    }

    /**
     * Konfirmasi hapus transaksi.
     */
    public function askDeleteTransaction(int $transactionId): void
    {
        $tx = Transaction::query()->where('wallet_id', $this->wallet->id)->find($transactionId);
        if ($tx === null) {
            return;
        }

        $isTransfer = in_array($tx->type, [TransactionTypeEnum::TRANSFER_IN, TransactionTypeEnum::TRANSFER_OUT], true)
            || !empty($tx->transfer_reference);
        $description = $isTransfer
            ? 'Transaksi pindah/terima uang ini beserta pasangannya akan dihapus dan saldo dikembalikan.'
            : 'Transaksi akan dibatalkan dan saldo kantong akan dipulihkan secara otomatis.';

        $this->dialog()
            ->question('Hapus Transaksi Ini?', $description)
            ->confirm('Ya, Hapus', 'confirmDeleteTransaction', $transactionId)
            ->cancel('Batal')
            ->send();
    }

    /**
     * Eksekusi hapus transaksi.
     */
    public function confirmDeleteTransaction(int $transactionId, TransactionService $transactionService): void
    {
        try {
            $transaction = Transaction::query()
                ->where('wallet_id', $this->wallet->id)
                ->findOrFail($transactionId);

            $transactionService->deleteTransaction($transaction->id);
            $this->wallet->refresh();
            unset($this->transactions, $this->walletStats);
            $this->toast()->success('Dihapus!', 'Transaksi berhasil dihapus dan saldo telah diperbarui.');
        } catch (\Throwable $e) {
            $this->toast()->error('Gagal!', $e->getMessage());
        }
    }

    /**
     * Menghitung total uang masuk dan keluar kantong utama pada bulan aktif.
     *
     * @return array{total_in: float, total_out: float}
     */
    #[Computed]
    public function walletStats(): array
    {
        $baseQuery = Transaction::query()
            ->where('wallet_id', $this->wallet->id)
            ->when($this->monthFilter !== '', function ($q) {
                $q->whereRaw("DATE_FORMAT(transaction_date, '%Y-%m') = ?", [$this->monthFilter]);
            });

        $incomeSum = (float) (clone $baseQuery)
            ->whereIn('type', [
                TransactionTypeEnum::INCOME,
                TransactionTypeEnum::TRANSFER_IN,
            ])
            ->sum('amount');

        $expenseSum = (float) (clone $baseQuery)
            ->whereIn('type', [
                TransactionTypeEnum::EXPENSE,
                TransactionTypeEnum::TRANSFER_OUT,
            ])
            ->sum('amount');

        return [
            'total_in' => round($incomeSum, 2),
            'total_out' => round($expenseSum, 2),
        ];
    }

    /**
     * Daftar pilihan kantong aktif lain untuk transfer.
     *
     * @return array<int, array{label: string, value: int, description: string}>
     */
    #[Computed]
    public function otherActiveWalletOptions(): array
    {
        return Wallet::query()
            ->active()
            ->where('id', '!=', $this->wallet->id)
            ->orderBy('name')
            ->get()
            ->map(fn (Wallet $w) => [
                'label' => $w->name,
                'value' => $w->id,
                'description' => 'Saldo: ' . $w->formattedBalance(),
            ])
            ->values()
            ->all();
    }

    /**
     * Pilihan kategori pemasukan.
     *
     * @return array<int, array{label: string, value: int}>
     */
    #[Computed]
    public function incomeCategoryOptions(): array
    {
        return TransactionCategory::query()
            ->where('type', CategoryTypeEnum::INCOME->value)
            ->orderBy('name')
            ->get()
            ->map(fn (TransactionCategory $c) => [
                'label' => $c->name,
                'value' => $c->id,
            ])
            ->values()
            ->all();
    }

    /**
     * Pilihan kategori pengeluaran.
     *
     * @return array<int, array{label: string, value: int}>
     */
    #[Computed]
    public function expenseCategoryOptions(): array
    {
        return TransactionCategory::query()
            ->where('type', CategoryTypeEnum::EXPENSE->value)
            ->orderBy('name')
            ->get()
            ->map(fn (TransactionCategory $c) => [
                'label' => $c->name,
                'value' => $c->id,
            ])
            ->values()
            ->all();
    }

    /**
     * Pilihan filter kategori (semua kategori untuk kantong ini).
     *
     * @return array<int, array{label: string, value: int}>
     */
    #[Computed]
    public function categoryFilterOptions(): array
    {
        return TransactionCategory::query()
            ->orderBy('name')
            ->get()
            ->map(fn (TransactionCategory $c) => [
                'label' => $c->name,
                'value' => $c->id,
            ])
            ->values()
            ->all();
    }

    /**
     * Label bulan aktif pada riwayat transaksi kantong utama.
     */
    #[Computed]
    public function activeMonthLabel(): string
    {
        return Carbon::createFromFormat('Y-m', $this->monthFilter ?: now()->format('Y-m'))
            ->locale('id')
            ->translatedFormat('F Y');
    }

    /**
     * Menandai apakah riwayat sudah menampilkan bulan berjalan.
     */
    #[Computed]
    public function isLatestMonth(): bool
    {
        return ($this->monthFilter ?: now()->format('Y-m')) >= now()->format('Y-m');
    }

    /**
     * Daftar riwayat mutasi transaksi kantong utama dengan filter lengkap.
     *
     * @return Collection<int, Transaction>
     */
    #[Computed]
    public function transactions(): Collection
    {
        $search = trim($this->search);

        return Transaction::query()
            ->with(['category', 'user'])
            ->where('wallet_id', $this->wallet->id)
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('description', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%")
                        ->orWhere('counterpart_wallet_name_snapshot', 'like', "%{$search}%")
                        ->orWhere('category_name_snapshot', 'like', "%{$search}%");
                });
            })
            ->when($this->monthFilter !== '', function ($q) {
                $q->whereRaw("DATE_FORMAT(transaction_date, '%Y-%m') = ?", [$this->monthFilter]);
            })
            ->when($this->flowFilter !== '', function ($q) {
                match ($this->flowFilter) {
                    'income' => $q->whereIn('type', [TransactionTypeEnum::INCOME, TransactionTypeEnum::TRANSFER_IN]),
                    'expense' => $q->whereIn('type', [TransactionTypeEnum::EXPENSE, TransactionTypeEnum::TRANSFER_OUT]),
                    'transfer' => $q->whereIn('type', [TransactionTypeEnum::TRANSFER_IN, TransactionTypeEnum::TRANSFER_OUT]),
                    default => null,
                };
            })
            ->when($this->categoryFilter !== null, function ($q) {
                $q->where('category_id', $this->categoryFilter);
            })
            ->latest('transaction_date')
            ->latest('id')
            ->get();
    }
};
?>