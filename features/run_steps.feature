Feature: Run a rule's steps
  In order to have "when this happens, do that" done for me
  As the owner
  I want a run to go through its rule's steps, wait when it has to, and tell me when it fails

  Rules:
    - Steps run in order. A step's inputs may refer to the trigger and to earlier steps' results.
    - call runs a tool operation. Its result is the operation's data. A failed read is
      tried again after 1, 5 and 25 minutes, then the run fails; so is a tool the catalog does not
      offer at the moment (its service restarting), and so is a call refused only with userErrors
      the step retries (retryErrors). Any other userError fails the run at once, unless the step
      accepts its code (acceptErrors).
    - A write with an unknown outcome waits for review. Only an explicit retry can repeat it.
    - check stops the run quietly when a condition does not hold.
    - The end of a run is announced to the other services, so another rule can start on it. The
      end of a run that stopped with nothing done (only checks and skipped steps) is not.
    - A step with if is skipped when its conditions do not all hold; the run goes on.
    - wait waits for the first matching event of the ones listed (its result), at most its timeout:
      then the run fails.
    - delay waits that long, then the run goes on.
    - notify sends a notification to the owner's phone, once.
    - A run that fails notifies the owner ("Automation failed"), unless its rule says not to.

  Background:
    Given the services publish "activities.activity.*, wornways.video.rendered, wornways.render.failed"
    And the services offer "activities_get" with the inputs "id: ID!"
    And the services offer the writing tool "wornways_render" with the inputs "preset: String, activityIds: [ID!], title: String"
    And the tool "activities_get" answers:
      """
      activity: { id: a1, name: Morning ride, sport: cycling, startedAt: "2026-12-15T06:00:00Z" }
      """

  Scenario: A step uses an earlier step's result
    Given the owner has the rule "Render new activities":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: activity
          call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
        - call: wornways_render
          inputs:
            preset: highlight
            activityIds: ["{{ steps.activity.activity.id }}"]
            title: "{{ steps.activity.activity.name }} ({{ steps.activity.activity.sport }})"
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then "wornways_render" was called with:
      """
      preset: highlight
      activityIds: [a1]
      title: Morning ride (cycling)
      """
    And the run succeeded

  Scenario: A check that does not hold stops the run quietly
    Given the owner has the rule "Only rides":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: activity
          call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
        - check:
            - { value: "{{ steps.activity.activity.sport }}", in: [running, walking] }
        - call: wornways_render
          inputs: { preset: highlight }
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the run is stopped
    And "wornways_render" was not called
    And the owner is not notified
    And the end of the run was announced

  Scenario: A run that stops with nothing done is not announced
    Given the owner has the rule "Only rides":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - if: [{ value: "{{ trigger.data.sport }}", equals: swimming }]
          call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
        - check: [{ value: "{{ trigger.data.sport }}", equals: cycling }]
        - call: wornways_render
          inputs: { preset: highlight }
      """
    When the event "activities.activity.imported" arrives with:
      """
      { id: a1, sport: running }
      """
    Then the run is stopped
    And the end of the run was not announced

  Scenario: A check of time: within the last hours
    Given it is "2026-12-15T08:00:00Z"
    And the owner has the rule "Recent only":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: activity
          call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
        - check:
            - { value: "{{ steps.activity.activity.startedAt }}", within: 1h }
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the run is stopped

  Scenario: A step whose if does not hold is skipped
    Given the owner has the rule "Notify runs":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: activity
          call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
        - id: running
          if: { value: "{{ steps.activity.activity.sport }}", equals: running }
          notify: { title: A run }
        - notify: { title: "New: {{ steps.activity.activity.name }}" }
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the step "running" is skipped
    And the owner is notified "New: Morning ride"
    And the owner is notified only once
    And the run succeeded

  Scenario: A wait ends with the event that matches, and gives it
    Given the tool "wornways_render" answers:
      """
      renderVideo: { render: { id: r1 } }
      """
    And the owner has the rule "Highlight":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: wornways_render
          inputs: { preset: highlight }
        - id: done
          wait:
            - event: wornways.video.rendered
              match: { data.jobId: "{{ steps.render.renderVideo.render.id }}" }
          timeout: 2h
        - notify: { title: Ready, link: "/videos?video={{ steps.done.data.id }}" }
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When the event "wornways.video.rendered" arrives with:
      """
      id: v0
      jobId: r0
      """
    Then the run is waiting
    When the event "wornways.video.rendered" arrives with:
      """
      id: v1
      jobId: r1
      """
    Then the run succeeded
    And the notification "Ready" links to "/videos?video=v1"

  Scenario: A wait that sees no matching event in time fails the run
    Given the tool "wornways_render" answers:
      """
      renderVideo: { render: { id: r1 } }
      """
    And the owner has the rule "Highlight":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: wornways_render
          inputs: { preset: highlight }
        - id: done
          wait: { event: wornways.video.rendered, match: { data.jobId: "{{ steps.render.renderVideo.render.id }}" } }
          timeout: 2h
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When 3 hours pass
    Then the run failed: "Step done: no matching event within 2h."
    And the owner is notified "Automation failed": "Highlight: Step done: no matching event within 2h."

  Scenario: A delay waits, then the run goes on
    Given the owner has the rule "Later":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - delay: 2d
        - notify: { title: Two days later }
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When 1 days pass
    Then the run is waiting
    And the owner is not notified
    When 1 days pass
    Then the run succeeded
    And the owner is notified "Two days later"

  Scenario: A call that cannot be run is tried again, then the run fails
    Given the tool "activities_get" cannot be run
    And the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: activities_get
          inputs: { id: a1 }
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When 1 minutes pass
    Then "activities_get" was called 2 times
    When 5 minutes pass
    Then "activities_get" was called 3 times
    And the run is waiting
    When 25 minutes pass
    Then "activities_get" was called 4 times
    And the run failed: "Step render failed 4 times: activities could not be reached"
    And the owner is notified "Automation failed"
    And the notification "Automation failed" links to its run

  Scenario: A call that works on its second try goes on
    Given the tool "activities_get" cannot be run once
    And the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: activities_get
          inputs: { id: a1 }
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When 1 minutes pass
    Then the run succeeded
    And the step "render" was tried 2 times

  Scenario: A userError fails the run at once
    Given the tool "wornways_render" answers the userError "NOT_IN_LIBRARY"
    And the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: wornways_render
          inputs: { preset: highlight }
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the run failed: "Step render: NOT_IN_LIBRARY: refused"
    And "wornways_render" was called 1 times

  Scenario: A userError the step retries is tried again, and the run goes on once it works
    Given the tool "wornways_render" answers the userError "NOT_IN_LIBRARY" once
    And the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: wornways_render
          inputs: { preset: highlight }
          retryErrors: [NOT_IN_LIBRARY]
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    Then the run is waiting
    When 1 minutes pass
    Then the run succeeded
    And the step "render" was tried 2 times

  Scenario: A userError the step retries fails the run after the last try
    Given the tool "wornways_render" answers the userError "NOT_IN_LIBRARY"
    And the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: wornways_render
          inputs: { preset: highlight }
          retryErrors: [NOT_IN_LIBRARY]
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When 31 minutes pass
    Then "wornways_render" was called 4 times
    And the run failed: "Step render failed 4 times: NOT_IN_LIBRARY: refused"
    And the owner is notified "Automation failed"

  Scenario: A userError the step does not retry fails the run at once, even beside one it retries
    Given the tool "wornways_render" answers the userError "INVALID"
    And the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: render
          call: wornways_render
          inputs: { preset: highlight }
          retryErrors: [NOT_IN_LIBRARY]
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the run failed: "Step render: INVALID: refused"
    And "wornways_render" was called 1 times

  Scenario: A userError the step accepts counts as done
    Given the services offer the destructive tool "wornways_delete_video" with the inputs "id: ID!"
    And the tool "wornways_delete_video" answers the userError "NOT_FOUND"
    And the owner has the rule "Clean up":
      """
      trigger: { event: wornways.video.rendered }
      steps:
        - call: wornways_delete_video
          inputs: { id: "{{ trigger.data.id }}" }
          allowDestructive: true
          acceptErrors: [NOT_FOUND]
      """
    When the event "wornways.video.rendered" arrives with:
      """
      id: v1
      """
    Then the run succeeded

  Scenario: A rule that does not notify of failures stays quiet
    Given the tool "wornways_render" answers the userError "INVALID"
    And the owner has the rule "Quiet", not notifying failures:
      """
      trigger: { event: activities.activity.imported }
      steps:
        - { id: render, call: wornways_render, inputs: { preset: highlight } }
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the run is failed
    And the owner is not notified

  Scenario: A tool not offered is tried again (its service may be restarting), then fails its step
    Given the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - { id: render, call: wornways_render, inputs: { preset: highlight } }
      """
    And the services no longer offer "wornways_render"
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the run is waiting
    When 31 minutes pass
    Then the run failed: "Step render failed 4 times: No service offers the tool wornways_render now."

  Scenario: A one-time movie alert waits for the right release and switches itself off
    Given the services publish "sync.item.received"
    And the owner has the rule "Movie":
      """
      trigger: { event: sync.item.received }
      steps:
        - check:
            - { value: "{{ trigger.data.source }}", equals: ncore }
            - { value: "{{ trigger.data.fields.category.0 }}", matches: "Film*" }
            - { value: "{{ trigger.data.title }}", matches: "*Paper*Kites*2026*1080p*" }
        - notify: { once: true, title: Ready, link: "/sources?item={{ trigger.data.id }}" }
      """
    When the event "sync.item.received" arrives with:
      """
      { source: ncore, id: i1, title: Paper.Kites.2026.720p, fields: { category: ["Film (ENG)"] } }
      """
    Then the owner is not notified
    And the rule "Movie" is on, not paused
    When 2 minutes pass
    When the event "sync.item.received" arrives with:
      """
      { source: ncore, id: i2, title: PAPER.KITES.2026.1080p, fields: { category: ["Film (HUN HD)"] } }
      """
    Then the notification "Ready" links to "/sources?item=i2"
    And the rule "Movie" switched itself off
    And the run succeeded
    When the event "sync.item.received" arrives with:
      """
      { source: ncore, id: i3, title: Paper.Kites.2026.1080p.v2, fields: { category: ["Film (ENG)"] } }
      """
    Then the owner is notified only once

  Scenario: A late genre can match, but a second match for the same movie is quiet
    Given the services publish "sync.item.received"
    And the owner has the rule "Discovery":
      """
      trigger: { event: sync.item.received }
      steps:
        - check:
            - { value: "{{ trigger.data.source }}", equals: imdbdiscovery }
            - { value: "{{ trigger.data.fields.genres }}", hasAny: [Sci-Fi, Drama] }
            - { value: "{{ trigger.data.fields.year.0 }}", greaterThan: 2026 }
        - notify: { oncePer: "{{ trigger.data.fields.imdbId.0 }}", title: New, link: "/sources?discovery={{ trigger.data.fields.imdbId.0 }}" }
      """
    When the event "sync.item.received" arrives with:
      """
      { source: imdbdiscovery, fields: { imdbId: [tt1], genres: [Sci-Fi] } }
      """
    Then the owner is not notified
    When the event "sync.item.received" arrives with:
      """
      { source: imdbdiscovery, fields: { imdbId: [tt1], genres: [Sci-Fi, Drama], year: ["2027"] } }
      """
    Then the notification "New" links to "/sources?discovery=tt1"
    When the event "sync.item.received" arrives with:
      """
      { source: imdbdiscovery, fields: { imdbId: [tt1], genres: [Drama], year: ["2028"] } }
      """
    Then the owner is notified only once
    And the rule "Discovery" is on, not paused

  Scenario: Discoveries stay independent across title changes and late tags
    Given the services publish "sync.item.received"
    And the owner has the rule "Movie":
      """
      trigger:
        event: sync.item.received
      steps:
        - check:
            - value: "{{ trigger.data.source }}"
              equals: imdbdiscovery
            - value: "{{ trigger.data.fields.genres }}"
              contains: Sci-Fi
        - notify:
            oncePer: "{{ trigger.data.fields.imdbId.0 }}"
            title: New Sci-Fi movie · {{ trigger.data.fields.displayTitle.0 }}
            text: "{{ trigger.data.fields.genreText.0 }}"
            link: /sources?discovery={{ trigger.data.fields.imdbId.0 }}
      """
    When the event "sync.item.received" arrives with:
      """
      {"source":"imdbdiscovery","fields":{"genres":["Sci-Fi"],"imdbId":["tt1"],"genreText":["Sci-Fi"],"displayTitle":["Moon (2026)"]}}
      """
    When the event "sync.item.received" arrives with:
      """
      {"source":"imdbdiscovery","fields":{"genres":[],"imdbId":["tt2"],"genreText":[""],"displayTitle":["Moon (2026)"]}}
      """
    When the event "sync.item.received" arrives with:
      """
      {"source":"imdbdiscovery","fields":{"genres":["Drama"],"imdbId":["tt1"],"genreText":["Drama"],"displayTitle":["Moon (2027)"]}}
      """
    When the event "sync.item.received" arrives with:
      """
      {"source":"imdbdiscovery","fields":{"genres":["Sci-Fi"],"imdbId":["tt1"],"genreText":["Sci-Fi"],"displayTitle":["Moon (2027)"]}}
      """
    Then the owner is notified only once
    When the event "sync.item.received" arrives with:
      """
      {"source":"imdbdiscovery","fields":{"genres":["Sci-Fi"],"imdbId":["tt2"],"genreText":["Sci-Fi"],"displayTitle":["Moon (2028)"]}}
      """
    Then the notification "New Sci-Fi movie · Moon (2028)" links to "/sources?discovery=tt2"
    And the rule "Movie" is on, not paused

  Scenario: Only a matching Hungarian 4K movie consumes the release alert
    Given the services publish "sync.item.received"
    And the owner has the rule "Movie":
      """
      trigger:
        event: sync.item.received
      ruleKey: release_tt123
      steps:
        - check:
            - value: "{{ trigger.data.source }}"
              equals: ncore
            - value: "{{ trigger.data.fields.category.0 }}"
              equals: Film (HUN HD)
            - value: "{{ trigger.data.title }}"
              hasPhrase:
                - paper kites
                - papírsárkány
            - value: "{{ trigger.data.title }}"
              hasPhrase:
                - "2026"
            - value: "{{ trigger.data.title }}"
              hasPhrase:
                - 2160p
                - 4K
                - UHD
            - value: "{{ trigger.data.title }}"
              lacksPhrase:
                - 1080p
                - 1080i
                - 720p
                - 576p
                - 480p
                - 360p
                - 1920x1080
                - 1280x720
        - notify:
            once: true
            title: Movie available on nCore
            text: "{{ trigger.data.title }}"
            link: /sources?item={{ trigger.data.id }}
      """
    When the event "sync.item.received" arrives with:
      """
      {"source":"ncore","id":"eng","title":"Paper.Kites-2026.2160p","fields":{"category":["Film (ENG HD)"]}}
      """
    When the event "sync.item.received" arrives with:
      """
      {"source":"ncore","id":"low","title":"Paper.Kites-2026.UHD.1080p","fields":{"category":["Film (HUN HD)"]}}
      """
    When the event "sync.item.received" arrives with:
      """
      {"source":"ncore","id":"series","title":"Paper.Kites-2026.2160p","fields":{"category":["Sorozat (HUN HD)"]}}
      """
    Then the owner is not notified
    When the event "sync.item.received" arrives with:
      """
      {"source":"ncore","id":"film","title":"Paper.Kites-2026.2160p","fields":{"category":["Film (HUN HD)"]}}
      """
    Then the notification "Movie available on nCore" links to "/sources?item=film"
    And the rule "Movie" switched itself off
    When the event "sync.item.received" arrives with:
      """
      {"source":"ncore","id":"again","title":"Paper.Kites-2026.4K","fields":{"category":["Film (HUN HD)"]}}
      """
    Then the owner is notified only once

  Scenario: An interrupted write needs review
    Given the tool "wornways_render" cannot be run
    And the owner has the rule "Render":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - call: wornways_render
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    And 5 minutes pass
    Then "wornways_render" was called 1 times
    And the run is uncertain
