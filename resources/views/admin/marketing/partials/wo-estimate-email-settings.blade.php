<div class="modal fade" id="marketingEstimateEmailSettingsModal" tabindex="-1"
     aria-labelledby="marketingEstimateEmailSettingsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" id="marketingEstimateEmailSettingsForm" method="POST" novalidate data-no-spinner
              action="{{ route('marketing.settings.wo-estimate-email.update') }}">
            <div class="modal-header">
                <h5 class="modal-title" id="marketingEstimateEmailSettingsTitle">WO Estimate email reminders</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <fieldset class="marketing-estimate-settings-grid">
                    <section aria-labelledby="marketingEstimateEventsTitle">
                        <h6 id="marketingEstimateEventsTitle" class="mb-3">Events</h6>
                        <ul class="list-unstyled mb-0">
                            <li>
                                <button type="button" class="marketing-estimate-event rounded w-100 text-start px-3 py-2"
                                        data-estimate-email-event="estimate_date_entered" aria-pressed="true">WO Estimate Date entered</button>
                            </li>
                            <li class="mt-2">
                                <button type="button" class="marketing-estimate-event rounded w-100 text-start px-3 py-2"
                                        data-estimate-email-event="estimate_not_sent" aria-pressed="false">WO Estimate preparation or sending overdue</button>
                            </li>
                        </ul>
                    </section>
                    <section aria-labelledby="marketingEstimateDeliveryTitle">
                        <h6 id="marketingEstimateDeliveryTitle" class="mb-3">Delivery</h6>
                        <label class="form-label" for="marketingWoEstimateEmailRecipients">Email recipients</label>
                        <textarea class="form-control" id="marketingWoEstimateEmailRecipients" name="marketing_wo_estimate_email_recipients"
                                  rows="4" maxlength="4000" autocomplete="off" spellcheck="false"
                                  aria-describedby="marketingEstimateEmailHelp">{{ $woEstimateEmailRecipients }}</textarea>
                        <div class="form-text" id="marketingEstimateEmailHelp">Separate addresses with a line break, comma, semicolon, or space.</div>
                        <div class="form-check mt-3 mb-3" data-estimate-date-only>
                            <input class="form-check-input" id="marketingEstimateSendImmediately" type="checkbox" name="send_immediately"
                                   value="1" @checked($woEstimateEmailDelivery['send_immediately'])>
                            <label class="form-check-label" for="marketingEstimateSendImmediately">Send immediately</label>
                        </div>
                        <label class="form-label mt-2" for="marketingEstimateRepeatDays">Days</label>
                        <input class="form-control w-auto" id="marketingEstimateRepeatDays" name="repeat_every_days"
                               type="number" min="0" max="365" step="1" required value="{{ $woEstimateEmailDelivery['repeat_every_days'] }}"
                               aria-describedby="marketingEstimateRepeatHelp">
                        <div class="form-check mt-3" data-estimate-date-only>
                            <input class="form-check-input" id="marketingEstimateRepeatEnabled" type="checkbox" name="repeat_enabled"
                                   value="1" @checked($woEstimateEmailDelivery['repeat_enabled']) @disabled($woEstimateEmailDelivery['repeat_every_days'] === 0)
                                   aria-describedby="marketingEstimateRepeatHelp">
                            <label class="form-check-label" for="marketingEstimateRepeatEnabled">Repeat reminders</label>
                        </div>
                        <p class="form-text mb-0" id="marketingEstimateRepeatHelp" data-estimate-date-only>With Send immediately off, the first email is due on WO Estimate Date plus these days. Zero days sends one email without a day delay. Repeats use the same interval while the WO is in Waiting Approval.</p>
                        <p class="form-text mb-0" id="marketingEstimateOpenHelp" data-estimate-open-only hidden>Enter Sales and management email addresses. Sends one reminder per active WO after this many calendar days from opening if the estimate is still incomplete or its sent date is blank. Leave recipients empty to disable.</p>
                    </section>
                    <section aria-labelledby="marketingEstimateTemplateTitle">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                            <h6 id="marketingEstimateTemplateTitle" class="mb-0">Email template</h6>
                            <button class="btn btn-sm btn-outline-secondary" type="button" id="marketingEstimateEmailPreviewButton"
                                    title="Preview email" aria-label="Preview email" aria-controls="marketingEstimateEmailPreview" aria-expanded="false"
                                    data-preview-url="{{ route('marketing.settings.wo-estimate-email.preview') }}">
                                <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div id="marketingEstimateEmailEditor">
                            <label class="form-label" for="marketingEstimateEmailSubject">Subject</label>
                            <input class="form-control mb-3" id="marketingEstimateEmailSubject" name="subject_template"
                                   type="text" maxlength="255" value="{{ $woEstimateEmailTemplates['subject_template'] }}">
                            <label class="form-label" for="marketingEstimateEmailBody">Message</label>
                            <textarea class="form-control font-monospace" id="marketingEstimateEmailBody" name="body_template" rows="10" maxlength="10000"
                                      aria-describedby="marketingEstimateTemplateHelp">{{ $woEstimateEmailTemplates['body_template'] }}</textarea>
                            <div class="form-text" id="marketingEstimateTemplateHelp">
                                Use <code>| Label | {variable}</code> for a table row and <code>[Link text]({workorder_url})</code> for a link.
                            </div>
                            <details class="small mt-2">
                                <summary>Available variables</summary>
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    @foreach($woEstimateEmailVariables as $variable)
                                        <button type="button" class="btn btn-sm btn-outline-secondary font-monospace"
                                                data-email-variable="{{ '{'.$variable.'}' }}">{{ '{'.$variable.'}' }}</button>
                                    @endforeach
                                    @foreach(array_diff($woEstimateOpenReminderVariables, $woEstimateEmailVariables) as $variable)
                                        <button type="button" class="btn btn-sm btn-outline-secondary font-monospace"
                                                data-email-variable="{{ '{'.$variable.'}' }}" data-estimate-open-only hidden>{{ '{'.$variable.'}' }}</button>
                                    @endforeach
                                </div>
                            </details>
                        </div>
                        <div id="marketingEstimateEmailPreview" hidden>
                            <p class="text-body-secondary small mb-2">Preview with sample workorder data</p>
                            <div class="marketing-estimate-email-preview border rounded p-3">
                                <h6 id="marketingEstimateEmailPreviewSubject" class="border-bottom pb-3 mb-3" tabindex="-1"></h6>
                                <div id="marketingEstimateEmailPreviewBody"></div>
                            </div>
                        </div>
                    </section>
                </fieldset>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary" disabled>Save</button>
            </div>
        </form>
    </div>
</div>
