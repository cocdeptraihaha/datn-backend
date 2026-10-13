<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">
            SaaS Platform Settings
        </x-slot>

        <x-slot name="description">
            Manage global settings for the SaaS platform including Zalo integration, Email SMTP, and billing configurations.
        </x-slot>

        <div class="space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <!-- Zalo ZOA Settings -->
                <x-filament::card>
                    <div class="flex items-center gap-4 mb-4">
                        <x-filament::icon
                            icon="heroicon-o-chat-bubble-oval-left-ellipsis"
                            class="w-8 h-8 text-primary-500"
                        />
                        <div>
                            <h3 class="text-lg font-medium">Zalo ZOA Configuration</h3>
                            <p class="text-sm text-gray-500">Configure global Zalo Official Account settings.</p>
                        </div>
                    </div>
                    <div class="mt-4">
                        <x-filament::button color="gray" outlined>
                            Configure Zalo ZOA
                        </x-filament::button>
                    </div>
                </x-filament::card>

                <!-- SMTP Settings -->
                <x-filament::card>
                    <div class="flex items-center gap-4 mb-4">
                        <x-filament::icon
                            icon="heroicon-o-envelope"
                            class="w-8 h-8 text-primary-500"
                        />
                        <div>
                            <h3 class="text-lg font-medium">Email SMTP Configuration</h3>
                            <p class="text-sm text-gray-500">Setup system-wide email delivery settings.</p>
                        </div>
                    </div>
                    <div class="mt-4">
                        <x-filament::button color="gray" outlined>
                            Configure SMTP
                        </x-filament::button>
                    </div>
                </x-filament::card>

                <!-- System Logs -->
                <x-filament::card>
                    <div class="flex items-center gap-4 mb-4">
                        <x-filament::icon
                            icon="heroicon-o-document-magnifying-glass"
                            class="w-8 h-8 text-primary-500"
                        />
                        <div>
                            <h3 class="text-lg font-medium">System Logs</h3>
                            <p class="text-sm text-gray-500">View platform-wide error and access logs.</p>
                        </div>
                    </div>
                    <div class="mt-4">
                        <x-filament::button color="gray" outlined>
                            View Logs
                        </x-filament::button>
                    </div>
                </x-filament::card>

                <!-- Global Invoices -->
                <x-filament::card>
                    <div class="flex items-center gap-4 mb-4">
                        <x-filament::icon
                            icon="heroicon-o-banknotes"
                            class="w-8 h-8 text-primary-500"
                        />
                        <div>
                            <h3 class="text-lg font-medium">Billing & Invoices</h3>
                            <p class="text-sm text-gray-500">Manage SaaS platform billing and tenant invoices.</p>
                        </div>
                    </div>
                    <div class="mt-4">
                        <x-filament::button color="gray" outlined>
                            Manage Invoices
                        </x-filament::button>
                    </div>
                </x-filament::card>
            </div>
        </div>
    </x-filament::section>
</x-filament-panels::page>
