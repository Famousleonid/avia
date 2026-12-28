@php($paperCountBadgeStyle = 'position: absolute; top: -5px; left: 2px; min-width: 20px; height: 20px; display: flex; align-items: center; justify-content: center; font-size: .7rem; padding: 0 5px;')
<div class="tdr-show-paper-extra ms-2" id="tdr-prl-paper-group">
                            @if($current_wo->isOverhaul() && ($kitPrlCount ?? 0) > 0)
                                <div class="position-relative d-inline-block ">
                                    <x-paper-button text="KIT"
                                                    href="{{ route('tdrs.kitForm', ['id' => $current_wo->id]) }}"
                                                    target="_blank" color="outline-primary"/>
                                    <span class="badge bg-success rounded-pill"
                                          style="{{ $paperCountBadgeStyle }}">{{ $kitPrlCount }}</span>
                                </div>
                            @endif
                            @if(($prlPartsCount ?? 0) > 0)
                                <div class="position-relative d-inline-block ">
                                    <x-paper-button text="PRL"
                                                    href="{{ route('tdrs.prlForm', ['id' => $current_wo->id]) }}"
                                                    target="_blank" color="outline-primary"/>
                                    <span class="badge bg-success rounded-pill"
                                          style="{{ $paperCountBadgeStyle }}">{{ $prlPartsCount }}</span>
                                </div>
                            @endif
                            @if(config('workorders.show_tdr_assy_composition'))
                                <div class="position-relative d-none" id="woAssyConfigurationTile">
                                    <x-paper-button text="{{ __('ASSY composition') }}" font-size="24px" color="outline-primary"
                                                    type="button" id="woAssyConfigurationOpen"
                                                    title="{{ __('Choose the assembly configuration for this workorder') }}"
                                                    aria-haspopup="dialog" aria-controls="woAssyConfigurationModal"
                                                    data-index-url="{{ route('workorders.assy-configuration.index', $current_wo) }}"
                                                    data-update-url="{{ route('workorders.assy-configuration.update', $current_wo) }}"
                                                    data-locked="{{ $current_wo->done_at ? '1' : '0' }}" />
                                    <span id="woAssyConfigurationPending" class="badge bg-warning text-dark rounded-pill d-none"
                                          style="{{ $paperCountBadgeStyle }}" aria-live="polite"></span>
                                </div>
                            @endif
                        </div>
