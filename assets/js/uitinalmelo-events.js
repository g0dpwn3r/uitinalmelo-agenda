jQuery(document).ready(function($) {
    const { endpoint, nonce, limit } = UitinalmeloConfig;
    let debounceTimeout;

    function fetchEvents() {
        $('.uitinalmelo-events__loading').show();
        $('.uitinalmelo-events__list').empty();

        const dateFrom = $('#uitinalmelo-date-from').val();
        const dateTo = $('#uitinalmelo-date-to').val();
        const searchTerm = $('#uitinalmelo-search').val();
        const category = $('#uitinalmelo-category').val();

        const data = {
            limit: UitinalmeloConfig.limit,
            date_from: dateFrom,
            date_to: dateTo,
            s: searchTerm,
            category: category
        };

        $.ajax({
            url: UitinalmeloConfig.endpoint,
            method: 'GET',
            data: data,
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', UitinalmeloConfig.nonce);
            },
            success: function(response) {
                if (response && response.events && response.events.length) {
                    response.events.forEach(event => {
                        $('.uitinalmelo-events__list').append(`
                            <a href="${event.permalink}" class="uitinalmelo-card">
                                ${event.image ? `<div class="card-image-container"><img src="${event.image}" alt="${event.title}"></div>` : ''}
                                <div class="card-content">
                                    <h2 class="card-title">${event.title}</h2>
                                    <div class="card-details">
                                        <div class="card-meta-item">
                                            <span class="meta-icon">📅</span>
                                            <span>${event.date}</span>
                                        </div>
                                        <div class="card-meta-item">
                                            <span class="meta-icon">🎭</span>
                                            <span>${event.category}</span>
                                        </div>
                                    </div>
                                </div>
                            </a>
                        `);
                    });
                } else {
                    $('.uitinalmelo-events__list').append('<p>Geen evenementen gevonden.</p>');
                }
                $('.uitinalmelo-events__loading').hide();
            },
            error: function(xhr, status, error) {
                $('.uitinalmelo-events__list').append('<p>Fout bij het laden van evenementen.</p>');
                $('.uitinalmelo-events__loading').hide();
                console.log('[JS Error] Fetch failed:', error);
            }
        });
    }

    $('#uitinalmelo-date-from, #uitinalmelo-date-to, #uitinalmelo-category').on('change', function() {
        fetchEvents();
    });

    $('#uitinalmelo-search').on('input', function() {
        clearTimeout(debounceTimeout);
        debounceTimeout = setTimeout(() => {
            fetchEvents();
        }, 300);
    });

    fetchEvents();
});