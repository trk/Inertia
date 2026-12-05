import { router } from '@inertiajs/react';

interface YachtCard {
  id: number;
  title: string;
  url: string;
  cabins: number;
  weeklyEur: string;
}

interface FleetSearchProps {
  filters: { region: string; page: number };
  yachts: YachtCard[];
  seasonalSummary?: { availableCount: number; basePort: string };
}

export default function FleetSearchPage({ filters, yachts, seasonalSummary }: FleetSearchProps) {
  const handleRegionChange = (region: string) => {
    router.get('/fleet/', { region }, { preserveState: true, only: ['yachts', 'filters'] });
  };

  return (
    <section className="aegean-fleet">
      <header>
        <h1>Aegean Voyages Fleet</h1>
        {seasonalSummary && (
          <p>
            {seasonalSummary.availableCount} yachts departing from {seasonalSummary.basePort}
          </p>
        )}
        <select value={filters.region} onChange={(e) => handleRegionChange(e.target.value)}>
          <option value="">All Marinas</option>
          <option value="gocek">Gocek Marina</option>
          <option value="bodrum">Bodrum Milta Marina</option>
        </select>
      </header>
      <div className="aegean-fleet-grid">
        {yachts.map((yacht) => (
          <article key={yacht.id}>
            <h2><a href={yacht.url}>{yacht.title}</a></h2>
            <p>{yacht.cabins} cabins · EUR {yacht.weeklyEur}/week</p>
          </article>
        ))}
      </div>
    </section>
  );
}
