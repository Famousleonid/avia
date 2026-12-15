<div class="modal" id="tdrStdWorkflowModal" tabindex="-1" aria-labelledby="tdrStdWorkflowTitle" aria-hidden="true"
     data-papers-url="{{ route('tdrs.show.fragments', ['id' => $current_wo->id, 'std_workflow_papers' => 1]) }}">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="tdrStdWorkflowTitle">Preview STD Review for WO {{ $current_wo->number }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-body-secondary mb-0" data-std-workflow-status role="status"></p>
                <div class="alert alert-danger mb-0" data-std-workflow-error role="alert" hidden></div>
                <div data-std-workflow-content></div>
            </div>
            <form class="modal-footer" method="POST" action="{{ route('workorders.std-workflow.apply', $current_wo) }}">
                @csrf
                @method('PATCH')
                <button type="button" class="btn btn-outline-secondary text-body" data-bs-dismiss="modal" data-std-workflow-keep>Keep current workflow</button>
                <button type="button" class="btn btn-outline-primary" data-std-workflow-retry hidden>Retry</button>
                <button type="submit" class="btn btn-primary" hidden>Apply STD Review to this WO</button>
            </form>
        </div>
    </div>
</div>
