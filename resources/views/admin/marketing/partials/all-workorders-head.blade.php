<thead>
    <tr>
        <th scope="col" data-wo-column="number" style="width: 90px">W/O No.</th>
        <th scope="col" data-wo-column="part" style="width: 112px">Part No.</th>
        <th scope="col" data-wo-column="description" style="width: 174px">Description</th>
        <th scope="col" data-wo-column="serial" style="width: 116px">S/N</th>
        <th scope="col" data-wo-column="customer" style="width: 200px">Customer</th>
        <th scope="col" data-wo-column="task" style="width: 130px">Scope of Work</th>
        <th scope="col" data-wo-column="received_date" style="width: 124px">Date Received</th>
        <th scope="col" data-wo-column="terms" style="width: 88px">Terms</th>
        <th scope="col" data-wo-column="estimate" style="width: 112px">WO Estimate</th>
        <th scope="col" data-wo-column="estimate_date" style="width: 132px">WO Estimate Date</th>
        <th scope="col" data-wo-column="estimate_approval" style="width: 110px" class="text-wrap">WO Estimate Approval</th>
        <th scope="col" data-wo-column="approval_date" style="width: 128px" class="marketing-approval-heading">Date of Approval</th>
        <th scope="col" data-wo-column="invoice" style="width: 112px">Invoiced</th>
        <th scope="col" data-wo-column="invoice_date" style="width: 132px">Invoice Date</th>
        <th scope="col" data-wo-column="invoice_paid" style="width: 132px">Invoice Paid</th>
        <th scope="col" data-wo-column="ro" style="width: 136px">Customer PO</th>
        <th scope="col" data-wo-column="stage" style="width: 144px">Work Stage</th>
        <th scope="col" data-wo-column="stage_date" style="width: 142px" class="marketing-stage-heading">Stage Date Entered</th>
        <th scope="col" data-wo-column="ecd" style="width: 124px" class="marketing-stage-heading" title="Estimated Completion Date">ECD</th>
        <th scope="col" data-wo-column="files" style="width: 110px">Files</th>
    </tr>
    <tr class="marketing-workorders-filter-row">
        <th><input type="search" data-workorder-filter="number" placeholder="WO #" aria-label="Workorder number filter"></th>
        <th><input type="search" data-workorder-filter="part" placeholder="P/N" aria-label="Part number filter"></th>
        <th><input type="search" data-workorder-filter="description" placeholder="Description" aria-label="Description filter"></th>
        <th><input type="search" data-workorder-filter="serial" placeholder="S/N" aria-label="Serial number filter"></th>
        <th>
            <div class="marketing-workorder-customer-filter">
                <select id="marketingWorkordersCustomerFilter" data-workorder-filter="customer_id" class="form-select form-select-sm" aria-label="Filter workorders by customer">
                    <option value="">All customers</option>
                    @if($initialWorkorderCustomer)
                        <option value="{{ $initialWorkorderCustomer->id }}" selected>{{ $initialWorkorderCustomer->name }}</option>
                    @endif
                </select>
                <button id="marketingWorkordersCustomerClear" class="marketing-search-clear" type="button"
                        title="Clear customer filter" aria-label="Clear customer filter" hidden>
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
        </th>
        <th>
            <button id="marketingAllWoTaskFilter" class="form-select form-select-sm text-start marketing-workorder-choice-select" type="button"
                    data-workorder-choice="task_ids" aria-label="Scope of Work filter" aria-expanded="false"
                    aria-controls="marketing-all-workorder-choice-task_ids">
                <i class="bi bi-funnel me-1" aria-hidden="true"></i><span data-choice-count>All</span>
            </button>
        </th>
        @include('admin.marketing.partials.workorder-date-filter', ['field' => 'received_date', 'label' => 'Date Received'])
        <th><input type="search" data-workorder-filter="terms" placeholder="Terms" aria-label="Terms filter"></th>
        <th><input type="search" data-workorder-filter="estimate" placeholder="Estimate" aria-label="Estimate filter"></th>
        @include('admin.marketing.partials.workorder-date-filter', ['field' => 'estimate_date', 'label' => 'WO Estimate Date'])
        <th></th>
        @include('admin.marketing.partials.workorder-date-filter', ['field' => 'approval_date', 'label' => 'Date of Approval'])
        <th><input type="search" data-workorder-filter="invoice" placeholder="Amount" aria-label="Invoiced amount filter"></th>
        @include('admin.marketing.partials.workorder-date-filter', ['field' => 'invoice_date', 'label' => 'Invoice Date'])
        @include('admin.marketing.partials.workorder-date-filter', ['field' => 'invoice_paid', 'label' => 'Invoice Paid'])
        <th><input type="search" data-workorder-filter="ro" placeholder="Customer PO" aria-label="Customer PO filter"></th>
        <th>
            <button id="marketingAllWoStageFilter" class="form-select form-select-sm text-start marketing-workorder-choice-select" type="button"
                    data-workorder-choice="stages" aria-label="Work Stage filter" aria-expanded="false"
                    aria-controls="marketing-all-workorder-choice-stages">
                <i class="bi bi-funnel me-1" aria-hidden="true"></i><span data-choice-count>All</span>
            </button>
        </th>
        <th></th>
        @include('admin.marketing.partials.workorder-date-filter', ['field' => 'ecd', 'label' => 'ECD'])
        <th></th>
    </tr>
</thead>
