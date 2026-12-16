<?php

namespace app\Services;

use PDF;
use Maatwebsite\Excel\Facades\Excel;
use app\Notifications\APIPasswordResetNotification;
use app\Exceptions\UserNotFoundException;

use app\Models\Payment;
use app\Models\Order;

use app\Exports\TransactionExport;

use app\Helpers;

/**
 * Transaction service class
 */
class TransactionService
{
    public $clientId = null;
    public $count = null;
    public $all = null;
    public $filters = [];
    public $user = null;

    public function transactions($with=[], $offset=0, $perPage=null)
    {
        $filter = $this->filters;
        $query = Payment::with($with)->where("purchase_type", Order::$type);

        if ($this->user !== null) {
            $query->whereHas('client', function($q) {
                $q->where('referer_id', $this->user->id)->where('referer_type', $this->user::class);
            });
        }

        if(array_key_exists('status', $filter)) {
            ($filter['status'] === null) ? $query->whereNull("confirmed") : $query->where("confirmed", $filter['status']);
        }

        if($this->clientId) $query->where("client_id", $this->clientId);
        // Grouped so the search ORs stay inside the client, status and referer filters above
        if(isset($filter['text'])) $query->where(function($textQuery) use($filter) {
            $textQuery->where("receipt_no", "LIKE", "%".$filter['text']."%")->orWhere("amount", $filter['text'])
            ->orWhereHas('client', function($q) use($filter) {
                $q->where("firstname", "LIKE", "%".$filter['text']."%")->orWhere("lastname", "LIKE", "%".$filter['text']."%");
            })
            ->orWhereHas('purchase', function($query2) use($filter) {
                $query2->whereHas('package', function($query3) use($filter) {
                    $query3->where("name", "LIKE", "%".$filter['text']."%")->orWhereHas('project', function($query4) use($filter) {
                        $query4->where("name", "LIKE", "%".$filter['text']."%");
                    });
                });
            });
        });
        if(isset($filter['date'])) $query = $query->whereDate("created_at", $filter['date']);
        if(isset($filter['fromDate'])) $query = $query->whereDate("created_at", ">=", $filter['fromDate']);
        if(isset($filter['toDate'])) $query = $query->whereDate("created_at", "<=", $filter['toDate']);
        if(isset($filter['projectType'])) $query = $query->whereHas('purchase', function($query1) use($filter) {
            $query1->whereHas('package', function($query2) use($filter) {
                $query2->whereHas('project', function($query3) use($filter) {
                    $query3->whereHas("projectType", function($query4) use($filter) {
                        $query4->where("name", $filter['projectType']);
                    });
                });
            });
        });
        if(isset($filter['paymentMethod'])) $query = $query->where("payment_mode_id", $filter['paymentMethod']);
        if(!empty($filter['completedOrOneOff'])) $query = $query->where(function($q) {
            // One-off orders - keep every (confirmed) payment, there's normally just one anyway.
            $q->whereIn("purchase_id", function($sub) {
                $sub->select("id")->from("orders")->where("is_installment", 0);
            })
            // Completed installment orders - keep only the final confirmed payment that
            // actually completed them, not every earlier in-progress deposit.
            ->orWhere(function($q2) {
                $q2->whereIn("purchase_id", function($sub) {
                    $sub->select("id")->from("orders")->where("is_installment", 1)->where("completed", 1);
                })->whereRaw(
                    "payments.id = (select max(p2.id) from payments p2 where p2.purchase_id = payments.purchase_id and p2.purchase_type = ? and p2.confirmed = 1)",
                    [Order::$type]
                );
            });
        });
        if($this->count) return $query->count();
        if($this->all) return $query->orderBy("created_at", "DESC")->get();

        if($perPage==null) $perPage=config('pagination.PER_PAGE');
        // dd($perPage);
        return $query->offset($offset)->limit($perPage)->orderBy("created_at", "DESC")->get();
        // dd($query->toSql(), $query->getBindings());
    }

    public function transaction($id, $with=[])
    {
        $query = Payment::with($with)->where("id", $id);
        if ($this->user !== null) {
            $query->whereHas('client', function($q) {
                $q->where('referer_id', $this->user->id)->where('referer_type', $this->user::class);
            });
        }
        return $query->first();
    }

    public function filter($filter, $with=[], $offset=0, $perPage=null)
    {
        $query = Payment::with($with);
        if($this->clientId) $query->where("client_id", $this->clientId);
        if(isset($filter['text'])) {
            $query = $query->where(function($q) use ($filter) {
                $q->where("receipt_no", "LIKE", "%".$filter['text']."%")->orWhereHas('purchase', function($query2) use($filter) {
                    $query2->whereHas('package', function($query3) use($filter) {
                        $query3->where("name", "LIKE", "%".$filter['text']."%")->orWhereHas('project', function($query4) use($filter) {
                            $query4->where("name", "LIKE", "%".$filter['text']."%");
                        });
                    });
                });
            });
        }
        if(isset($filter['date'])) $query = $query->whereDate("created_at", $filter['date']);
        if(isset($filter['projectType'])) $query = $query->whereHas('purchase', function($query1) use($filter) {
            $query1->whereHas('package', function($query2) use($filter) {
                $query2->whereHas('project', function($query3) use($filter) {
                    $query3->whereHas("projectType", function($query4) use($filter) {
                        $query4->where("name", $filter['projectType']);
                    });
                });
            });
        });
        if($this->count) return $query->count();
        return $query->orderBy("created_at", "DESC")->offset($offset)->limit($perPage)->get();
        // $query = $query->orderBy("created_at", "DESC")->offset($offset)->limit($perPage);

        // $sql = vsprintf(
        //     str_replace('?', "'%s'", $query->toSql()),
        //     $query->getBindings()
        // );
        
        // dd($sql);
    }

    public function exportToExcel($transactions, $headingConfig = null)
    {
        return Excel::download(
            new TransactionExport($transactions, $headingConfig),
            'transactions-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    public function exportToPDF($transactions, $clientName, $headingConfig = null)
    {
        $export = new TransactionExport($transactions, $headingConfig);
        $data = [
            'headings' => $export->headings(),
            'transactions' => $transactions,
            'name' => $clientName,
            'mappedData' => $transactions->map(function ($transaction) use ($export) {
                return $export->map($transaction);
            })
        ];

        $pdf = PDF::loadView('exports.pdf.transactions', $data);
        return $pdf->download('transactions-' . now()->format('Y-m-d') . '.pdf');
    }
    
}
